<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * Root: keeps users' Laravel queue workers running under the admin's process manager
 * (systemd or Supervisor, Settings `workers_backend`). Called by the dispatcher every minute.
 *
 * Like the rest of the root side it never reads a file the user controls. The worker settings
 * come from `runner.php --workers`, run as the user; every value is checked again here
 * (WorkerGroup, Php::versions(), the base path inside the home directory) before it goes
 * into a unit file, and the worker itself runs as the user, through bin/queue-worker.sh.
 *
 * data/run/workers.json (root only) records every unit this class created, so it can stop
 * them when settings change, a site is removed, the user loses access or is suspended, the
 * admin switches the process manager, or the plugin is uninstalled.
 * data/workers/<user>.json (root:<user's group> 0640) tells the user's pages how their
 * workers are doing; data/status/_workers.json does the same for the admin page.
 */
final class QueueWorkers
{
    public const PREFIX = 'lgd-';
    /** A user's settings are read again at least this often (seconds), to repair drift. */
    public const SYNC_EVERY = 600;
    /** Reasons a group does not run (status files, shown on the site page). */
    public const REASONS = [
        'disabled' => 'Turned off in the site settings.',
        'no_release' => 'Waiting for the first deployment.',
        'limit' => 'Not started: the administrator allows %d worker processes per account.',
        'php' => 'Not started: the PHP version of the site is no longer installed.',
        'base_path' => 'Not started: the base path of the site is not inside your home directory.',
        'unsafe' => 'Not started: a setting contains characters that cannot be used in a worker command.',
    ];

    private const RUNNER_TIMEOUT = '60s';

    public function __construct(private Env $env)
    {
    }

    public static function registryFile(Env $env): string
    {
        return $env->dataDir . '/run/workers.json';
    }

    public static function statusDir(Env $env): string
    {
        return $env->dataDir . '/workers';
    }

    public static function statusFile(Env $env, string $user): string
    {
        return self::statusDir($env) . '/' . $user . '.json';
    }

    /** Ask for a sync of the user's workers in the next dispatcher run (after a deployment). */
    public static function markDirty(Env $env, string $user): void
    {
        if (preg_match(Access::USER_PATTERN, $user) === 1) {
            @touch(self::dirtyFile($env, $user));
        }
    }

    /**
     * lgd-<user>-<site>-<group>-<hash>: readable in `systemctl list-units`, and the hash keeps
     * alice + site x-y apart from alice-x + site y.
     */
    public static function unitName(string $user, string $site, string $group): string
    {
        return self::PREFIX . "{$user}-{$site}-{$group}-" . substr(hash('sha256', "{$user}\0{$site}\0{$group}"), 0, 6);
    }

    /**
     * One dispatcher pass: follow a change of process manager, stop the workers of users who
     * may no longer have them, sync users whose settings changed (or that are due), and
     * record how every worker is doing.
     *
     * @param list<string> $eligible users the dispatcher would run (allowed, not suspended, with sites)
     */
    public function tick(Settings $settings, array $eligible, float $budget = 40.0): void
    {
        $lock = $this->lock(false);
        if ($lock === null) {
            return;
        }
        $deadline = microtime(true) + $budget;
        $errors = [];
        try {
            $reg = $this->loadRegistry();
            $name = (string) $settings->get('workers_backend');
            $backend = WorkerBackend::for($this->env, $name);

            if ($reg['backend'] !== $name) {
                // Another process manager (or off): take everything down under the old one;
                // the new one starts the workers in the syncs below.
                $old = WorkerBackend::for($this->env, $reg['backend']);
                foreach ($reg['users'] as $u) {
                    if ($old !== null && $u['groups'] !== []) {
                        $errors = [...$errors, ...$old->remove($u['groups'])];
                    }
                }
                $reg = ['backend' => $name, 'users' => []];
                $this->clearStatusFiles();
            }
            if ($backend === null) {
                $this->saveRegistry($reg);
                $this->writeSummary($name, [], $errors);
                return;
            }
            $problem = $backend->problem();
            if ($problem !== null) {
                $this->saveRegistry($reg);
                $this->writeSummary($name, [], [...$errors, $problem]);
                return;
            }

            // Users who may no longer have workers: no access, suspended, deleted, no sites.
            $allowed = array_flip($eligible);
            foreach (array_keys($reg['users']) as $user) {
                if (!isset($allowed[$user])) {
                    $errors = [...$errors, ...$backend->remove($reg['users'][$user]['groups'])];
                    unset($reg['users'][$user]);
                    $this->deleteStatusFile($user);
                }
            }

            foreach ($this->dueUsers($reg, $eligible) as $user) {
                if (microtime(true) > $deadline) {
                    break; // the rest in the next run
                }
                $this->syncUser($user, $backend, $settings, $reg);
                $this->saveRegistry($reg); // after each user: a crash must not forget created units
            }

            $states = $this->refreshStatus($backend, $reg, $settings);
            $this->saveRegistry($reg);
            $this->writeSummary($name, $states, $errors);
        } catch (\Throwable $e) {
            $this->writeSummary((string) $settings->get('workers_backend'), [], [...$errors, $e->getMessage()]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Stop and remove every worker this plugin created (uninstall).
     *
     * @return list<string> errors
     */
    public function removeAll(): array
    {
        $lock = $this->lock(true);
        try {
            $reg = $this->loadRegistry();
            $errors = [];
            $units = [];
            foreach ($reg['users'] as $u) {
                $units += $u['groups'];
            }
            foreach (['systemd', 'supervisor'] as $name) {
                $backend = WorkerBackend::for($this->env, $name);
                if ($backend === null || $backend->problem() !== null) {
                    continue;
                }
                $mine = $name === $reg['backend'] ? $units : [];
                // Units on disk that the registry lost track of (a crash between apply and save).
                foreach ($backend->installed() as $unit) {
                    $mine[$unit] ??= ['processes' => WorkerGroup::MAX_PROCESSES];
                }
                $errors = [...$errors, ...$backend->remove($mine)];
            }
            $this->saveRegistry(['backend' => 'off', 'users' => []]);
            $this->clearStatusFiles();
            return $errors;
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Turn a user's worker report into specs, one per group that runs.
     *
     * @return array{0:array<string,array>,1:array<string,array<string,string>>} unit => spec, and site => group => reason for groups that do not run
     */
    public function build(array $pw, string $home, array $report, int $maxProcesses, WorkerBackend $backend): array
    {
        $user = (string) $pw['name'];
        $unixGroup = (string) (posix_getgrgid((int) $pw['gid'])['name'] ?? $user);
        $versions = Php::versions($this->env);
        $homeOk = preg_match('~^/[A-Za-z0-9_./-]+$~', $home) === 1 && Fs::normalize($home) === rtrim($home, '/');
        $desired = [];
        $notes = [];
        $used = 0;
        foreach (array_slice(is_array($report['workers'] ?? null) ? $report['workers'] : [], 0, 200) as $entry) {
            $site = is_array($entry) ? ($entry['site'] ?? null) : null;
            if (!is_string($site) || preg_match(UserData::ID_PATTERN, $site) !== 1 || isset($notes[$site])) {
                continue;
            }
            $notes[$site] = [];
            $php = is_string($entry['php'] ?? null) ? ($versions[$entry['php']] ?? null) : null;
            $base = is_string($entry['base_path'] ?? null) ? Fs::normalize($entry['base_path']) : null;
            $baseOk = $homeOk && $base !== null && $base !== rtrim($home, '/') && Fs::isWithin($base, $home)
                && preg_match('~^/[A-Za-z0-9_./-]+$~', $base) === 1;
            foreach (WorkerGroup::cleanList($entry['groups'] ?? []) as $g) {
                $reason = match (true) {
                    !$g['enabled'] => 'disabled',
                    $php === null => 'php',
                    !$baseOk => 'base_path',
                    ($entry['has_release'] ?? false) !== true => 'no_release',
                    $used + $g['processes'] > $maxProcesses => 'limit',
                    default => null,
                };
                if ($reason === null) {
                    $unit = self::unitName($user, $site, $g['name']);
                    $spec = [
                        'unit' => $unit,
                        'user' => $user,
                        'unix_group' => $unixGroup,
                        'site' => $site,
                        'name' => $g['name'],
                        'processes' => $g['processes'],
                        'stop_wait' => WorkerGroup::stopWait($g),
                        'command' => [
                            '/usr/bin/env', '-i',
                            'HOME=' . rtrim($home, '/'), 'USER=' . $user, 'LOGNAME=' . $user,
                            'PATH=/usr/local/bin:/usr/bin:/bin', 'LANG=C.UTF-8',
                            '/bin/sh', $this->env->pluginDir . '/bin/queue-worker.sh',
                            (string) $base, $php, "{$site}-{$g['name']}",
                            ...WorkerGroup::arguments($g),
                        ],
                    ];
                    try {
                        $spec['hash'] = hash('sha256', $backend->render($spec));
                        $desired[$unit] = $spec;
                        $used += $g['processes'];
                        continue;
                    } catch (\InvalidArgumentException) {
                        $reason = 'unsafe';
                    }
                }
                $notes[$site][$g['name']] = $reason;
            }
        }
        return [$desired, $notes];
    }

    private function syncUser(string $user, WorkerBackend $backend, Settings $settings, array &$reg): void
    {
        $previous = $reg['users'][$user]['groups'] ?? [];
        $pw = posix_getpwnam($user);
        if (!is_array($pw) || (int) $pw['uid'] === 0) {
            $backend->remove($previous);
            unset($reg['users'][$user]);
            return;
        }
        $home = $this->homeOf($pw);
        // Taken before the runner reads sites.json, so a save while it runs is seen next time.
        $signature = self::signature($home);
        @unlink(self::dirtyFile($this->env, $user));

        $report = null;
        $error = null;
        try {
            [$code, $stdout, $stderr] = Proc::capture(Worker::runnerCommand($this->env, $pw, ['--workers'], self::RUNNER_TIMEOUT), '/', null);
            $report = self::parseReport($stdout);
            if ($report === null) {
                $error = 'Could not read the worker settings (exit ' . $code . '): ' . substr(trim($stderr . "\n" . $stdout), 0, 500);
            }
        } catch (\Throwable $e) {
            $error = 'Could not read the worker settings: ' . $e->getMessage();
        }
        if ($report === null) {
            // Never read a failed run as "no workers": keep what runs, try again later.
            $reg['users'][$user] = array_merge(
                ['groups' => [], 'notes' => []],
                $reg['users'][$user] ?? [],
                ['synced_at' => time(), 'signature' => $signature, 'error' => $error],
            );
            return;
        }

        [$desired, $notes] = $this->build($pw, $home, $report, $settings->int('max_worker_processes'), $backend);
        $errors = $backend->apply($desired, $previous);
        $groups = [];
        foreach ($desired as $unit => $spec) {
            $groups[$unit] = ['site' => $spec['site'], 'group' => $spec['name'], 'processes' => $spec['processes'], 'hash' => $spec['hash']];
        }
        $reg['users'][$user] = [
            'groups' => $groups,
            'notes' => $notes,
            'synced_at' => time(),
            'signature' => $signature,
            'error' => $errors !== [] ? implode(' ', $errors) : null,
        ];
    }

    /**
     * Users to sync, most urgent first: changed settings or a deployment, then never synced,
     * then those not synced for SYNC_EVERY seconds.
     *
     * @return list<string>
     */
    private function dueUsers(array $reg, array $eligible): array
    {
        $now = time();
        $urgent = [];
        $periodic = [];
        foreach ($eligible as $user) {
            $u = $reg['users'][$user] ?? null;
            $pw = posix_getpwnam($user);
            $changed = $u !== null && is_array($pw) && self::signature($this->homeOf($pw)) !== ($u['signature'] ?? null);
            if ($changed || is_file(self::dirtyFile($this->env, $user))) {
                $urgent[] = $user;
            } elseif ($u === null || $now - (int) $u['synced_at'] >= self::SYNC_EVERY) {
                $periodic[$user] = $u === null ? 0 : (int) $u['synced_at'];
            }
        }
        asort($periodic);
        return [...$urgent, ...array_keys($periodic)];
    }

    /**
     * Ask the process manager how every worker is doing and write the users' status files.
     *
     * @return array<string,array> user => site => group => status (for the admin summary)
     */
    private function refreshStatus(WorkerBackend $backend, array $reg, Settings $settings): array
    {
        $units = [];
        foreach ($reg['users'] as $u) {
            foreach ($u['groups'] as $unit => $g) {
                $units[$unit] = (int) $g['processes'];
            }
        }
        $states = $units !== [] ? $backend->status($units) : [];
        $all = [];
        $max = $settings->int('max_worker_processes');
        foreach ($reg['users'] as $user => $u) {
            $sites = [];
            foreach ($u['groups'] as $unit => $g) {
                $sites[$g['site']][$g['group']] = self::groupStatus($states[$unit] ?? [], (int) $g['processes']);
            }
            foreach ($u['notes'] as $site => $groups) {
                foreach ($groups as $group => $reason) {
                    $sites[$site][$group] = [
                        'state' => $reason === 'disabled' ? 'disabled' : 'not_started',
                        'running' => 0,
                        'processes' => 0,
                        'since' => null,
                        'restarts' => null,
                        'reason' => sprintf(self::REASONS[$reason] ?? $reason, $max),
                    ];
                }
            }
            $all[$user] = $sites;
            // Without workers nothing changes between syncs: write only what is new.
            $before = Store::read(self::statusFile($this->env, $user));
            if ($u['groups'] === [] && ($before['synced_at'] ?? null) === (int) $u['synced_at'] && ($before['sites'] ?? null) == $sites && ($before['backend'] ?? null) === $backend->name()) {
                continue;
            }
            $this->writeStatusFile($user, [
                'backend' => $backend->name(),
                'updated_at' => time(),
                'synced_at' => (int) $u['synced_at'],
                'signature' => $u['signature'],
                'error' => $u['error'],
                'sites' => $sites,
            ]);
        }
        return $all;
    }

    /** @param array<int,array{state:string,since:?int,restarts:?int}> $processes */
    private static function groupStatus(array $processes, int $n): array
    {
        $running = 0;
        $since = null;
        $restarts = null;
        $counts = [];
        for ($i = 1; $i <= $n; $i++) {
            $p = $processes[$i] ?? ['state' => 'unknown', 'since' => null, 'restarts' => null];
            $counts[$p['state']] = ($counts[$p['state']] ?? 0) + 1;
            if ($p['state'] === 'running') {
                $running++;
                $since = $since === null || ($p['since'] !== null && $p['since'] > $since) ? $p['since'] : $since;
            }
            if ($p['restarts'] !== null) {
                $restarts = ($restarts ?? 0) + $p['restarts'];
            }
        }
        // The worst state of any process speaks for the group.
        $state = 'running';
        foreach (['failed', 'restarting', 'stopped', 'stopping', 'starting', 'unknown'] as $s) {
            if (isset($counts[$s])) {
                $state = $s;
                break;
            }
        }
        return ['state' => $state, 'running' => $running, 'processes' => $n, 'since' => $since, 'restarts' => $restarts, 'reason' => null];
    }

    private function writeSummary(string $backend, array $states, array $errors): void
    {
        $users = [];
        foreach ($states as $user => $sites) {
            foreach ($sites as $site => $groups) {
                foreach ($groups as $g) {
                    $row = &$users[$user]['sites'][$site];
                    $row['running'] = ($row['running'] ?? 0) + $g['running'];
                    $row['processes'] = ($row['processes'] ?? 0) + $g['processes'];
                    $row['failed'] = ($row['failed'] ?? 0) + (in_array($g['state'], ['failed', 'restarting'], true) ? 1 : 0);
                    unset($row);
                }
            }
        }
        Worker::writeStatus($this->env, '_workers', [
            'backend' => $backend,
            'updated_at' => time(),
            'error' => $errors !== [] ? substr(implode(' ', array_unique($errors)), 0, 2000) : null,
            'users' => $users,
        ]);
    }

    private function writeStatusFile(string $user, array $data): void
    {
        $dir = self::statusDir($this->env);
        if (is_link($dir) || is_link(self::statusFile($this->env, $user))) {
            throw new \RuntimeException("{$dir} must not contain symbolic links");
        }
        Fs::ensureDir($dir, 0711);
        $file = self::statusFile($this->env, $user);
        Store::write($file, $data, 0640);
        // Readable by the user (DirectAdmin runs their pages as them), by nobody else.
        $pw = posix_getpwnam($user);
        if (!$this->env->testMode && posix_geteuid() === 0 && is_array($pw)) {
            @chown($file, 0);
            @chgrp($file, (int) $pw['gid']);
        }
    }

    private function deleteStatusFile(string $user): void
    {
        $file = self::statusFile($this->env, $user);
        if (is_file($file) && !is_link($file)) {
            @unlink($file);
        }
    }

    private function clearStatusFiles(): void
    {
        $dir = self::statusDir($this->env);
        if (is_dir($dir) && !is_link($dir)) {
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    /** @return array{backend:string,users:array<string,array>} */
    private function loadRegistry(): array
    {
        $reg = Store::read(self::registryFile($this->env));
        $users = [];
        foreach (is_array($reg['users'] ?? null) ? $reg['users'] : [] as $user => $u) {
            if (preg_match(Access::USER_PATTERN, (string) $user) === 1 && is_array($u)) {
                $users[(string) $user] = [
                    'groups' => is_array($u['groups'] ?? null) ? $u['groups'] : [],
                    'notes' => is_array($u['notes'] ?? null) ? $u['notes'] : [],
                    'synced_at' => (int) ($u['synced_at'] ?? 0),
                    'signature' => is_string($u['signature'] ?? null) ? $u['signature'] : null,
                    'error' => is_string($u['error'] ?? null) ? $u['error'] : null,
                ];
            }
        }
        $backend = (string) ($reg['backend'] ?? 'off');
        return ['backend' => isset(Settings::WORKER_BACKENDS[$backend]) ? $backend : 'off', 'users' => $users];
    }

    private function saveRegistry(array $reg): void
    {
        Store::write(self::registryFile($this->env), $reg, 0600);
    }

    /** @return resource|null */
    private function lock(bool $wait)
    {
        Fs::ensureDir($this->env->dataDir . '/run', 0700);
        $lock = @fopen($this->env->dataDir . '/run/workers.lock', 'c');
        if ($lock === false) {
            return null;
        }
        if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        return $lock;
    }

    private static function dirtyFile(Env $env, string $user): string
    {
        return $env->dataDir . '/run/workers-sync-' . $user;
    }

    /**
     * Identity of the user's sites.json (inode, size, mtime). Sites::save() replaces the file,
     * so every save changes it. Root only stats the file, it does not read it, and lstat()
     * does not follow a symbolic link (whose target the user could learn about this way).
     */
    public static function signature(string $home): ?string
    {
        $file = rtrim($home, '/') . '/.laravel-github-deploy/sites.json';
        clearstatcache(true, $file);
        $st = @lstat($file);
        return is_array($st) ? $st['ino'] . ':' . $st['size'] . ':' . $st['mtime'] : null;
    }

    private function homeOf(array $pw): string
    {
        return ($this->env->testMode && (int) $pw['uid'] === posix_geteuid() ? UserData::testHome() : null) ?? (string) $pw['dir'];
    }

    private static function parseReport(string $stdout): ?array
    {
        $lines = array_filter(array_map('trim', explode("\n", $stdout)), static fn (string $l) => $l !== '');
        $last = end($lines);
        $data = $last !== false ? json_decode($last, true) : null;
        return is_array($data) && is_array($data['workers'] ?? null) ? $data : null;
    }
}
