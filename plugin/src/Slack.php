<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * Tells the user in Slack how a deployment or rollback ended, through an incoming webhook:
 * the site's own, or else the user's global one (Credentials). Runs as the user.
 *
 * Slack never changes the outcome of a deployment: one attempt with a short timeout, and a
 * failure is only remembered in the site's state for the site page.
 */
final class Slack
{
    public const WEBHOOK_HOST = 'https://hooks.slack.com';

    /** Seconds; PHP-FPM is reloaded only after the runner has finished. */
    private const TIMEOUT = 5;

    public function __construct(private Env $env, private UserData $ud)
    {
    }

    /** Send the result of a finished history entry, if the site wants it. Never throws. */
    public function notify(Site $site, array $entry): void
    {
        try {
            if (!self::wants($site->slackNotify, (string) ($entry['status'] ?? ''))) {
                return;
            }
            $creds = new Credentials($this->ud);
            $webhook = $creds->slackWebhookFor($site->id);
            if ($webhook === null) {
                return;
            }
            $error = $this->send($webhook, self::message($site, $entry, $this->logUrl($creds->panelUrl(), $site->id, (string) ($entry['id'] ?? ''))));
            State::update($this->ud, $site->id, static function (array $s) use ($error, $webhook): array {
                $s['slack_error'] = $error === null ? null : ['message' => $error, 'at' => time(), 'webhook' => self::fingerprint($webhook)];
                return $s;
            });
        } catch (\Throwable) {
            // The deployment is finished and recorded; a notification must not undo that.
        }
    }

    /** Whether a site with this setting (Site::SLACK_NOTIFY) reports an entry with this status. */
    public static function wants(string $setting, string $status): bool
    {
        return match ($setting) {
            'all' => in_array($status, ['success', 'failed', 'failed_after_activation'], true),
            'failures' => in_array($status, ['failed', 'failed_after_activation'], true),
            default => false,
        };
    }

    /** The last failure to reach the site's current webhook, for the site page. */
    public static function lastError(Site $site, array $state, ?string $webhook): ?array
    {
        $e = $state['slack_error'] ?? null;
        if (!is_array($e) || $webhook === null || $site->slackNotify === 'off' || ($e['webhook'] ?? null) !== self::fingerprint($webhook)) {
            return null;
        }
        return ['message' => (string) ($e['message'] ?? ''), 'at' => (int) ($e['at'] ?? 0)];
    }

    /** Address of the plugin's log page for one deployment; null without a DirectAdmin address. */
    public function logUrl(?string $panel, string $siteId, string $entryId): ?string
    {
        if ($panel === null || $entryId === '') {
            return null;
        }
        return $panel . '/CMD_PLUGINS/' . rawurlencode($this->env->slug()) . '/log.html?' . http_build_query(['site' => $siteId, 'id' => $entryId]);
    }

    /** The webhook payload for a finished history entry. */
    public static function message(Site $site, array $entry, ?string $logUrl): array
    {
        $status = (string) ($entry['status'] ?? '');
        $rollback = ($entry['type'] ?? '') === 'rollback';
        $ok = $status === 'success';
        $label = self::escape((string) ($entry['label'] ?? ''), 200);
        $host = '*' . self::escape($site->hostname, 253) . '*';
        $title = match (true) {
            $rollback && $ok => "✅ {$host} was rolled back to {$label}",
            $rollback => "❌ Rollback of {$host} to {$label} failed",
            $ok => "✅ {$label} was deployed to {$host}",
            $status === 'failed_after_activation' => "⚠️ {$label} is live on {$host}, but its deployment failed afterwards",
            default => "❌ Deployment of {$label} to {$host} failed",
        };

        $lines = [];
        $message = self::escape((string) ($entry['message'] ?? ''), 300);
        if ($message !== '') {
            $author = self::escape((string) ($entry['author'] ?? ''), 100);
            $lines[] = $message . ($author !== '' ? " ({$author})" : '');
        }
        $facts = [
            ucfirst($site->environment),
            ($entry['trigger'] ?? '') === 'auto' ? 'Automatic' : (($entry['trigger'] ?? '') === 'manual' ? 'Started by hand' : ''),
            is_string($entry['sha'] ?? null) && $entry['sha'] !== '' ? 'Commit ' . self::escape(substr($entry['sha'], 0, 7), 7) : '',
            !$rollback && is_int($entry['started_at'] ?? null) && is_int($entry['finished_at'] ?? null)
                ? 'Took ' . gd_duration($entry['finished_at'] - $entry['started_at']) : '',
        ];
        $lines[] = implode(' · ', array_filter($facts, static fn (string $f): bool => $f !== ''));
        $error = self::escape((string) ($entry['error'] ?? ''), 1000);
        if ($error !== '') {
            $lines[] = '*Error:* ' . $error;
        }
        $links = array_filter([
            $logUrl !== null ? self::link($logUrl, 'View log in DirectAdmin') : '',
            ($github = self::githubUrl($site, $entry)) !== null ? self::link($github, 'View on GitHub') : '',
        ], static fn (string $l): bool => $l !== '');
        if ($links !== []) {
            $lines[] = implode(' · ', $links);
        }

        return [
            'text' => $title,
            'unfurl_links' => false,
            'unfurl_media' => false,
            'attachments' => [[
                'color' => $ok ? '#2eb67d' : ($status === 'failed_after_activation' ? '#ecb22e' : '#e01e5a'),
                'blocks' => [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines)]]],
            ]],
        ];
    }

    public static function testMessage(string $user): array
    {
        return ['text' => '👋 Laravel Github deploy can post here. Deployment results of ' . self::escape($user, 64) . ' will appear in this channel.'];
    }

    /** @return ?string why it failed (never contains the webhook URL), or null when Slack accepted it */
    public function send(string $webhook, array $payload): ?string
    {
        if (!Validate::slackWebhook($webhook)) {
            return 'The saved Slack webhook URL is not valid.';
        }
        if (!function_exists('curl_init')) {
            return 'The PHP curl extension is required.';
        }
        // Redirects are not followed: the request goes to Slack and nowhere else.
        $ch = curl_init($this->env->slackBase() . substr($webhook, strlen(self::WEBHOOK_HOST)));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'User-Agent: laravel-github-deploy-directadmin-plugin'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            return 'Could not reach Slack: ' . curl_error($ch);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status === 200) {
            return null;
        }
        // Slack answers with a short code, such as no_service or channel_is_archived.
        $code = preg_match('/^[a-z_]{1,60}$/D', trim((string) $body)) === 1 ? trim((string) $body) : '';
        return match (true) {
            $status === 429 => 'Slack is receiving too many messages (429).',
            $code === 'channel_is_archived' => 'The Slack channel of this webhook is archived.',
            in_array($status, [403, 404, 410], true) => "Slack no longer accepts this webhook ({$status}" . ($code !== '' ? ", {$code}" : '') . '). Create a new one in Slack.',
            default => "Slack returned HTTP {$status}" . ($code !== '' ? ": {$code}" : '') . '.',
        };
    }

    public static function mask(string $webhook): string
    {
        return self::WEBHOOK_HOST . '/services/…' . substr($webhook, -4);
    }

    /** Tells whether an error belongs to the webhook in use, without storing the webhook in state. */
    private static function fingerprint(string $webhook): string
    {
        return substr(hash('sha256', $webhook), 0, 16);
    }

    /** One line of plain text for Slack's mrkdwn; without < and > it cannot hold links or mentions. */
    private static function escape(string $text, int $max): string
    {
        // Invalid UTF-8 would make every /u pattern below fail.
        $text = (string) json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
        $text = gd_trim(trim((string) preg_replace('/\s+/u', ' ', $text)), $max);
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    private static function link(string $url, string $text): string
    {
        return '<' . str_replace(['&', '<', '>', '|'], ['&amp;', '%3C', '%3E', '%7C'], $url) . '|' . $text . '>';
    }

    private static function githubUrl(Site $site, array $entry): ?string
    {
        $url = $entry['url'] ?? null;
        if (is_string($url) && str_starts_with($url, 'https://')) {
            return $url;
        }
        $sha = $entry['sha'] ?? null;
        return is_string($sha) && Validate::sha($sha) ? "https://github.com/{$site->repo}/commit/{$sha}" : null;
    }
}
