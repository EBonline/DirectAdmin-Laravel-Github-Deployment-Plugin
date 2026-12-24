<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * GitHub tokens and Slack webhooks, each a user default plus optional per-site overrides, and the
 * DirectAdmin address Slack messages link to (credentials.json, 0600).
 */
final class Credentials
{
    public function __construct(private UserData $ud)
    {
    }

    private function data(): array
    {
        return $this->normalize(Store::read($this->ud->credentialsFile(), []));
    }

    public function defaultToken(): ?string
    {
        return $this->data()['default'];
    }

    public function siteToken(string $siteId): ?string
    {
        $t = $this->data()['sites'][$siteId] ?? null;
        return is_string($t) && $t !== '' ? $t : null;
    }

    public function tokenFor(string $siteId): ?string
    {
        return $this->siteToken($siteId) ?? $this->defaultToken();
    }

    public function setDefault(?string $token): void
    {
        $this->update(static function (array $d) use ($token): array {
            $d['default'] = $token;
            return $d;
        });
    }

    public function setSite(string $siteId, ?string $token): void
    {
        $this->update(static function (array $d) use ($siteId, $token): array {
            if ($token === null) {
                unset($d['sites'][$siteId]);
            } else {
                $d['sites'][$siteId] = $token;
            }
            return $d;
        });
    }

    public function slackWebhook(): ?string
    {
        return $this->data()['slack']['default'];
    }

    public function siteSlackWebhook(string $siteId): ?string
    {
        $w = $this->data()['slack']['sites'][$siteId] ?? null;
        return is_string($w) && $w !== '' ? $w : null;
    }

    /** The site's own webhook replaces the global one. */
    public function slackWebhookFor(string $siteId): ?string
    {
        return $this->siteSlackWebhook($siteId) ?? $this->slackWebhook();
    }

    public function setSlackWebhook(?string $webhook): void
    {
        $this->update(static function (array $d) use ($webhook): array {
            $d['slack']['default'] = $webhook;
            return $d;
        });
    }

    public function setSiteSlackWebhook(string $siteId, ?string $webhook): void
    {
        $this->update(static function (array $d) use ($siteId, $webhook): array {
            if ($webhook === null) {
                unset($d['slack']['sites'][$siteId]);
            } else {
                $d['slack']['sites'][$siteId] = $webhook;
            }
            return $d;
        });
    }

    /** DirectAdmin's address (http(s)://host[:port]); deployments run from cron, which does not know it. */
    public function panelUrl(): ?string
    {
        $url = $this->data()['slack']['panel'];
        return $url !== null ? Validate::panelUrl($url) : null;
    }

    public function setPanelUrl(?string $url): void
    {
        $this->update(static function (array $d) use ($url): array {
            $d['slack']['panel'] = $url;
            return $d;
        });
    }

    private function update(callable $fn): void
    {
        Store::update($this->ud->credentialsFile(), fn (array $raw): array => $fn($this->normalize($raw)), [], 0600);
    }

    private function normalize(array $d): array
    {
        $slack = is_array($d['slack'] ?? null) ? $d['slack'] : [];
        return [
            'default' => is_string($d['default'] ?? null) ? $d['default'] : null,
            'sites' => is_array($d['sites'] ?? null) ? $d['sites'] : [],
            'slack' => [
                'default' => is_string($slack['default'] ?? null) ? $slack['default'] : null,
                'sites' => is_array($slack['sites'] ?? null) ? $slack['sites'] : [],
                'panel' => is_string($slack['panel'] ?? null) ? $slack['panel'] : null,
            ],
        ];
    }

    public static function mask(?string $token): string
    {
        if ($token === null || $token === '') {
            return 'not set';
        }
        $prefix = str_starts_with($token, 'github_pat_') ? 'github_pat_' : substr($token, 0, 4);
        return $prefix . '…' . substr($token, -4);
    }
}
