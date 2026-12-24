<?php

declare(strict_types=1);

namespace GitDeploy;

final class Site
{
    /** testing follows a branch, staging follows pre-releases, production follows releases. */
    public const ENVIRONMENTS = ['testing', 'staging', 'production'];

    /**
     * Names in the base path that the shared directory, or without one a shared path, may not
     * take: the release layout and the web roots of a DirectAdmin domain directory.
     */
    public const RESERVED_NAMES = ['releases', 'current', 'public_html', 'private_html'];

    /** Deployment results sent to Slack. */
    public const SLACK_NOTIFY = ['all', 'failures', 'off'];

    public string $id = '';
    public string $hostname = '';
    public string $basePath = '';
    /** Folder in the repository that holds the app; only it becomes the release. '' = the repository root. */
    public string $appDir = '';
    /** Served directory, relative to the release (the application directory when one is set). */
    public string $webDir = 'public';
    public string $environment = 'testing';
    public string $repo = '';
    public string $branch = 'main';
    public bool $autoDeploy = true;
    public string $php = 'default';
    /** @var list<string> */
    public array $sharedPaths = ['.env', 'storage'];
    /** Folder in the base path that holds the shared paths; '' keeps them in the base path itself. */
    public string $sharedDirName = 'shared';
    public int $keepReleases = 5;
    public string $script = '';
    public int $createdAt = 0;
    /** Which results go to Slack (SLACK_NOTIFY); nothing is sent without a webhook. */
    public string $slackNotify = 'all';
    /** @var list<array> queue worker groups (WorkerGroup), run by the admin's process manager */
    public array $workers = [];

    public static function fromArray(array $a): self
    {
        $s = new self();
        $s->id = (string) ($a['id'] ?? '');
        $s->hostname = (string) ($a['hostname'] ?? '');
        $s->basePath = (string) ($a['base_path'] ?? '');
        $app = (string) ($a['app_dir'] ?? '');
        $s->appDir = Fs::isSafeRelative($app) ? $app : '';
        $s->webDir = (string) ($a['web_dir'] ?? 'public');
        $s->environment = self::environment($a['environment'] ?? null);
        $s->repo = (string) ($a['repo'] ?? '');
        $s->branch = (string) ($a['branch'] ?? 'main');
        $s->autoDeploy = (bool) ($a['auto_deploy'] ?? true);
        $s->php = (string) ($a['php'] ?? 'default');
        $s->sharedPaths = array_values(array_filter(array_map('strval', (array) ($a['shared_paths'] ?? [])), static fn (string $p) => Fs::isSafeRelative($p)));
        // Sites saved before this setting existed have no key and use shared/.
        $dir = is_string($a['shared_dir'] ?? null) ? $a['shared_dir'] : 'shared';
        $s->sharedDirName = Validate::sharedDir($dir) ? $dir : 'shared';
        $s->keepReleases = max(1, (int) ($a['keep_releases'] ?? 5));
        $s->script = (string) ($a['script'] ?? '');
        $s->createdAt = (int) ($a['created_at'] ?? 0);
        $notify = $a['slack_notify'] ?? null;
        $s->slackNotify = in_array($notify, self::SLACK_NOTIFY, true) ? $notify : 'all';
        $s->workers = WorkerGroup::cleanList($a['workers'] ?? []);
        return $s;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'hostname' => $this->hostname,
            'base_path' => $this->basePath,
            'app_dir' => $this->appDir,
            'web_dir' => $this->webDir,
            'environment' => $this->environment,
            'repo' => $this->repo,
            'branch' => $this->branch,
            'auto_deploy' => $this->autoDeploy,
            'php' => $this->php,
            'shared_paths' => $this->sharedPaths,
            'shared_dir' => $this->sharedDirName,
            'keep_releases' => $this->keepReleases,
            'script' => $this->script,
            'created_at' => $this->createdAt,
            'slack_notify' => $this->slackNotify,
            'workers' => $this->workers,
        ];
    }

    /** A known environment, or testing. */
    public static function environment(mixed $value): string
    {
        return in_array($value, self::ENVIRONMENTS, true) ? $value : 'testing';
    }

    public function isProduction(): bool
    {
        return $this->environment === 'production';
    }

    public function isStaging(): bool
    {
        return $this->environment === 'staging';
    }

    /** Deploys tags of GitHub releases (production) or pre-releases (staging) rather than a branch head. */
    public function followsReleases(): bool
    {
        return $this->isProduction() || $this->isStaging();
    }

    public function currentPath(): string
    {
        return $this->basePath . '/current';
    }

    /** The path the domain's document root must point to. */
    public function docrootPath(): string
    {
        return $this->webDir === '.' ? $this->currentPath() : $this->currentPath() . '/' . $this->webDir;
    }

    /** Where the shared paths live: <base>/<shared dir>, or the base path when there is none. */
    public function sharedDir(): string
    {
        return $this->sharedDirName === '' ? $this->basePath : $this->basePath . '/' . $this->sharedDirName;
    }

    /**
     * Paths in the base path that belong to this site's layout, which another site's base path
     * may not be in: releases/, current, and the shared directory or, without one, each shared path.
     *
     * @return list<string>
     */
    public function reservedPaths(): array
    {
        $names = ['releases', 'current', ...($this->sharedDirName !== '' ? [$this->sharedDirName] : $this->sharedPaths)];
        return array_map(fn (string $n): string => $this->basePath . '/' . $n, $names);
    }

    /** What this site follows, for display. */
    public function sourceLabel(): string
    {
        return match ($this->environment) {
            'production' => 'latest release',
            'staging' => 'latest pre-release' . ($this->branch !== '' ? ' on ' . $this->branch : ''),
            default => 'branch ' . $this->branch,
        };
    }
}
