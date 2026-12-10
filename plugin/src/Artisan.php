<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * Artisan commands run by hand from the interface, in the live release, as the user.
 *
 * The API (already running as the user) records the command and starts bin/command.php
 * detached (setsid), so the request returns at once. bin/command.php runs
 * `php artisan …` without a shell, writes the output to a log the page follows, and
 * records how it ended. One command per site at a time; it can be stopped.
 */
final class Artisan
{
    public const HISTORY_LIMIT = 20;
    public const MAX_INPUT = 1000;

    /** Interactive or never-ending: they would only wait for input or run until the timeout. */
    public const BLOCKED = [
        'tinker', 'db', 'serve', 'pail', 'horizon',
        'queue:work', 'queue:listen', 'schedule:work', 'octane:start', 'reverb:start',
    ];

    /**
     * Throw data away (key:generate makes encrypted data and sessions unreadable). They are
     * confirmed first, on production sites by typing the hostname, and then run with
     * --force: Laravel's own "Are you sure?" would otherwise cancel them under --no-interaction.
     */
    public const DESTRUCTIVE = [
        'migrate:fresh', 'migrate:reset', 'migrate:refresh', 'migrate:rollback', 'db:wipe', 'db:seed',
        'key:generate', 'queue:clear', 'queue:flush',
    ];

    /** Destructive commands without a --force option (they never ask). */
    private const NO_FORCE = ['queue:flush'];

    /** How long starting a command waits for a GitHub check of the site to finish, in seconds. */
    private const SITE_LOCK_WAIT = 5;

    /** Offered as one-click buttons. */
    public const SHORTCUTS = [
        'about', 'optimize:clear', 'optimize', 'migrate:status', 'migrate --force',
        'queue:restart', 'storage:link', 'schedule:list', 'route:list',
    ];

    /** A command still marked running without its lock held is given this long to take it. */
    private const START_GRACE = 30;

    public function __construct(
        private Env $env,
        private UserData $ud,
        private Settings $settings,
    ) {
    }

    // ------------------------------------------------------------- parsing

    /**
     * Splits what the user typed into arguments, as a shell would split words, but without
     * any expansion: single and double quotes group, a backslash escapes the next character.
     * A leading `php artisan` or `artisan` is dropped. Empty input is `list`.
     *
     * @return list<string>
     * @throws \InvalidArgumentException with a message for the user
     */
    public static function parse(string $input): array
    {
        $input = trim($input);
        if (strlen($input) > self::MAX_INPUT) {
            throw new \InvalidArgumentException('The command is too long (at most ' . self::MAX_INPUT . ' characters).');
        }
        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $input) === 1) {
            throw new \InvalidArgumentException('Enter one command on a single line.');
        }
        if (preg_match('//u', $input) !== 1) {
            throw new \InvalidArgumentException('The command is not valid UTF-8.');
        }

        $args = [];
        $word = null; // null: between words
        $quote = null;
        $len = strlen($input);
        for ($i = 0; $i < $len; $i++) {
            $c = $input[$i];
            if ($quote === "'") {
                if ($c === "'") {
                    $quote = null;
                } else {
                    $word .= $c;
                }
                continue;
            }
            if ($quote === '"') {
                if ($c === '"') {
                    $quote = null;
                } elseif ($c === '\\' && $i + 1 < $len && in_array($input[$i + 1], ['"', '\\'], true)) {
                    $word .= $input[++$i];
                } else {
                    $word .= $c;
                }
                continue;
            }
            if ($c === ' ' || $c === "\t") {
                if ($word !== null) {
                    $args[] = $word;
                    $word = null;
                }
                continue;
            }
            $word ??= '';
            if ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '\\') {
                if ($i + 1 >= $len) {
                    throw new \InvalidArgumentException('The command ends with a backslash.');
                }
                $word .= $input[++$i];
            } else {
                $word .= $c;
            }
        }
        if ($quote !== null) {
            throw new \InvalidArgumentException('A quote is not closed.');
        }
        if ($word !== null) {
            $args[] = $word;
        }

        if (($args[0] ?? null) === 'php' && ($args[1] ?? null) === 'artisan') {
            $args = array_slice($args, 2);
        } elseif (($args[0] ?? null) === 'artisan') {
            $args = array_slice($args, 1);
        }
        if ($args === []) {
            return ['list'];
        }

        if (str_starts_with($args[0], '-')) {
            // Options alone (`--version`) are fine; options before the command name are not,
            // because an option's value could then be mistaken for the command.
            foreach ($args as $a) {
                if (!str_starts_with($a, '-')) {
                    throw new \InvalidArgumentException('Put the command name first, before its options.');
                }
            }
            return $args;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9:_.-]{0,100}$/', $args[0]) !== 1) {
            throw new \InvalidArgumentException("{$args[0]} is not an Artisan command name.");
        }
        return $args;
    }

    /** The command name of parsed arguments, or null when there are only options. */
    public static function commandName(array $args): ?string
    {
        $first = $args[0] ?? null;
        return is_string($first) && !str_starts_with($first, '-') ? strtolower($first) : null;
    }

    /**
     * Whether $name is $full or an abbreviation Artisan would expand to it: Symfony accepts
     * a prefix of every `:` part (`tink` is tinker, `m:f` is migrate:fresh).
     */
    public static function abbreviates(string $name, string $full): bool
    {
        $a = explode(':', strtolower($name));
        $b = explode(':', $full);
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $part) {
            if ($part === '' || !str_starts_with($b[$i], $part)) {
                return false;
            }
        }
        return true;
    }

    public static function blockedAs(array $args): ?string
    {
        return self::matching($args, self::BLOCKED);
    }

    public static function destructiveAs(array $args): ?string
    {
        return self::matching($args, self::DESTRUCTIVE);
    }

    private static function matching(array $args, array $names): ?string
    {
        $name = self::commandName($args);
        if ($name === null) {
            return null;
        }
        foreach ($names as $full) {
            if (self::abbreviates($name, $full)) {
                return $full;
            }
        }
        return null;
    }

    /** How the arguments are shown: `php artisan …`, quoted where needed. */
    public static function display(array $args): string
    {
        $words = array_map(static function (string $a): string {
            if ($a !== '' && preg_match('/^[A-Za-z0-9_:.,=\/@%+-]+$/', $a) === 1) {
                return $a;
            }
            return "'" . str_replace("'", "'\\''", $a) . "'";
        }, $args);
        return 'php artisan ' . implode(' ', $words);
    }

    /**
     * The arguments as run: interaction off (stdin is /dev/null) and no colour codes in the
     * log. The flags go right after the command name, so a `--` later on cannot turn them
     * into arguments.
     */
    public static function argv(array $args): array
    {
        $flags = array_values(array_diff(['--no-interaction', '--no-ansi'], $args));
        $at = self::commandName($args) !== null ? 1 : 0;
        array_splice($args, $at, 0, $flags);
        return $args;
    }

    /**
     * The arguments of a confirmed destructive command: --force added right after the command
     * name (before any `--`), unless it is there already or the command has no such option.
     */
    public static function forced(array $args): array
    {
        $destructive = self::destructiveAs($args);
        if ($destructive === null || in_array($destructive, self::NO_FORCE, true)) {
            return $args;
        }
        $end = array_search('--', $args, true);
        $options = $end === false ? $args : array_slice($args, 0, (int) $end);
        if (in_array('--force', $options, true)) {
            return $args;
        }
        array_splice($args, 1, 0, ['--force']);
        return $args;
    }

    // ------------------------------------------------------------ API side

    /** Directory of the live release, or null when there is none with an artisan file. */
    public static function releaseDir(Site $site): ?string
    {
        $real = realpath($site->currentPath());
        return $real !== false && is_file($real . '/artisan') ? $real : null;
    }

    /** Records the command and starts bin/command.php detached. Returns the history entry. */
    public function start(Site $site, string $input, string $confirm): array
    {
        try {
            $args = self::parse($input);
        } catch (\InvalidArgumentException $e) {
            throw ApiError::validation(['command' => $e->getMessage()], $e->getMessage());
        }
        if (($blocked = self::blockedAs($args)) !== null) {
            $msg = "php artisan {$blocked} waits for input or keeps running, so it cannot run here. Use SSH for it.";
            throw ApiError::validation(['command' => $msg], $msg);
        }
        $destructive = self::destructiveAs($args);
        if ($destructive !== null) {
            // The page sends the hostname once the user has confirmed (typed it, on production).
            $confirmed = strtolower(trim($confirm)) === $site->hostname;
            if (!$confirmed && $site->isProduction()) {
                throw ApiError::validation(['confirm' => "Type {$site->hostname} to confirm."], "{$destructive} can delete data. Type {$site->hostname} to confirm.");
            }
            if ($confirmed) {
                $args = self::forced($args);
            }
        }
        if (self::releaseDir($site) === null) {
            throw new ApiError(409, 'no_release', 'This site has no live release with an artisan file yet. Deploy it first.');
        }
        $deployBusy = 'A deployment is running. Run the command when it has finished.';
        if (State::read($this->ud, $site->id)['running'] !== null) {
            throw ApiError::busy($deployBusy);
        }
        $this->reconcile($site);

        $now = time();
        $entry = null;
        // The runner holds the site lock while it checks GitHub and deploys, and does not start
        // a deployment while a command runs: holding it here makes that check and this one atomic.
        $lock = $this->lockSite($site->id);
        try {
            State::update($this->ud, $site->id, function (array $s) use ($site, $args, $destructive, $now, $deployBusy, &$entry): array {
                if ($s['running'] !== null) {
                    throw ApiError::busy($deployBusy);
                }
                if ($s['command_running'] !== null) {
                    throw ApiError::busy('Another command is still running. Wait for it, or stop it first.');
                }
                $ids = array_column($s['commands'], 'id');
                $id = 'cmd-' . date('YmdHis', $now);
                for ($n = 2; in_array($id, $ids, true); $n++) {
                    $id = 'cmd-' . date('YmdHis', $now) . '-' . $n;
                }
                $entry = [
                    'id' => $id,
                    'command' => self::display($args),
                    'args' => $args,
                    'destructive' => $destructive !== null,
                    'status' => 'running',
                    'exit_code' => null,
                    'error' => null,
                    'release' => (new Releases($site->basePath))->currentId(),
                    'started_at' => $now,
                    'finished_at' => null,
                ];
                array_unshift($s['commands'], $entry);
                $s['command_running'] = ['id' => $id, 'started_at' => $now, 'pgid' => null, 'stop_requested' => false];
                return $this->prune($site->id, $s);
            });
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        try {
            $this->spawn($site->id, $entry['id']);
        } catch (\Throwable $e) {
            $this->finish($site->id, $entry['id'], ['status' => 'failed', 'error' => 'Could not start the command: ' . $e->getMessage()]);
            throw new ApiError(500, 'server', 'Could not start the command: ' . $e->getMessage());
        }
        return $entry;
    }

    /** Stops the running command (its whole process group). */
    public function stop(Site $site, string $id): string
    {
        $this->reconcile($site);
        $state = State::update($this->ud, $site->id, static function (array $s) use ($id): array {
            if (($s['command_running']['id'] ?? null) === $id) {
                $s['command_running']['stop_requested'] = true;
            }
            return $s;
        });
        $running = $state['command_running'];
        if (($running['id'] ?? null) !== $id) {
            return 'The command had already finished.';
        }
        $pgid = (int) ($running['pgid'] ?? 0);
        if ($pgid > 1 && $this->isLocked($site->id)) {
            @posix_kill(-$pgid, 15);
            return 'Stopping the command…';
        }
        // Not started yet: bin/command.php sees stop_requested once it has the pid.
        return 'Stopping the command…';
    }

    /**
     * A command still marked running while nothing holds its lock was interrupted (server
     * reboot, killed process) or never started; record that.
     */
    public function reconcile(Site $site): void
    {
        $running = State::read($this->ud, $site->id)['command_running'];
        if ($running === null || time() - (int) ($running['started_at'] ?? 0) < self::START_GRACE || $this->isLocked($site->id)) {
            return;
        }
        $id = (string) ($running['id'] ?? '');
        $stopped = !empty($running['stop_requested']);
        $this->finish($site->id, $id, $stopped
            ? ['status' => 'stopped']
            : ['status' => 'failed', 'error' => 'The command was interrupted.']);
    }

    /**
     * Whether a command of the site is running (or about to start), so the runner must not
     * deploy or roll back now. Called by the runner while it holds the site lock.
     */
    public function blocksDeploys(Site $site): bool
    {
        $this->reconcile($site);
        return State::read($this->ud, $site->id)['command_running'] !== null;
    }

    /**
     * Takes the site lock (the one the runner holds while it checks GitHub and deploys).
     * A GitHub check holds it only briefly, so wait a moment for one.
     *
     * @return resource
     */
    private function lockSite(string $siteId)
    {
        $fh = @fopen($this->ud->lockFile($siteId), 'c');
        if ($fh === false) {
            throw new ApiError(500, 'server', 'Could not open the lock file of the site.');
        }
        for ($waited = 0; !flock($fh, LOCK_EX | LOCK_NB); $waited++) {
            if ($waited >= self::SITE_LOCK_WAIT * 4) {
                fclose($fh);
                throw ApiError::busy(State::read($this->ud, $siteId)['running'] !== null
                    ? 'A deployment is running. Run the command when it has finished.'
                    : 'The site is being checked for a new version on GitHub. Try again in a moment.');
            }
            usleep(250000);
        }
        return $fh;
    }

    private function isLocked(string $siteId): bool
    {
        $fh = @fopen($this->ud->commandLockFile($siteId), 'c');
        if ($fh === false) {
            return false;
        }
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    private function spawn(string $siteId, string $id): void
    {
        $vars = [
            'HOME' => $this->ud->home,
            'USER' => $this->ud->user,
            'LOGNAME' => $this->ud->user,
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'C.UTF-8',
        ] + $this->env->testVars();
        $assign = implode(' ', array_map(
            static fn (string $k, string $v): string => escapeshellarg($k . '=' . $v),
            array_keys($vars),
            $vars,
        ));
        $setsid = Proc::which(['/usr/bin/setsid', '/bin/setsid']) ?? 'setsid';
        $envBin = Proc::which(['/usr/bin/env', '/bin/env']) ?? 'env';
        // Its own session, and no file descriptor of this request left open: DirectAdmin
        // finishes the request while the command runs on.
        $cmd = sprintf(
            '%s %s -i %s %s -c %s %s %s %s </dev/null >/dev/null 2>&1 &',
            escapeshellarg($setsid),
            escapeshellarg($envBin),
            $assign,
            escapeshellarg($this->env->phpCli()),
            escapeshellarg($this->env->phpIni()),
            escapeshellarg($this->env->pluginDir . '/bin/command.php'),
            escapeshellarg($siteId),
            escapeshellarg($id),
        );
        exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new \RuntimeException("the shell exited with code {$code}");
        }
    }

    // -------------------------------------------------------- command side

    /** Runs a recorded command (bin/command.php). Returns its final status. */
    public function execute(Site $site, string $id): string
    {
        $lock = @fopen($this->ud->commandLockFile($site->id), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return 'busy';
        }
        try {
            $state = State::read($this->ud, $site->id);
            if (($state['command_running']['id'] ?? null) !== $id) {
                return 'gone'; // finished or reconciled meanwhile
            }
            $entry = null;
            foreach ($state['commands'] as $c) {
                if (($c['id'] ?? null) === $id) {
                    $entry = $c;
                }
            }
            $args = is_array($entry['args'] ?? null) ? array_values(array_map('strval', $entry['args'])) : [];
            return $this->runCommand($site, $id, $args, !empty($state['command_running']['stop_requested']));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function runCommand(Site $site, string $id, array $args, bool $stopRequested): string
    {
        $log = new DeployLog($this->ud->logFile($site->id, $id));
        $started = time();
        $fields = ['status' => 'failed', 'exit_code' => null, 'error' => null];
        try {
            if ($stopRequested) {
                throw new \RuntimeException('Stopped before it started.');
            }
            if ($args === []) {
                throw new \RuntimeException('The command was not recorded.');
            }
            $dir = self::releaseDir($site);
            if ($dir === null) {
                throw new \RuntimeException('This site has no live release with an artisan file.');
            }
            $php = Php::binary($this->env, $site->php);
            $timeout = $this->settings->int('deploy_timeout');
            $vars = Deployer::baseEnv($this->env, $this->ud, $this->settings, $site)
                + ['NO_COLOR' => '1', 'COLUMNS' => '120']
                + $this->env->testVars();
            $log->line('$ ' . self::display($args));
            $log->line("in {$dir} with {$php}, stops after {$timeout} minutes");

            $setsid = Proc::which(['/usr/bin/setsid', '/bin/setsid']) ?? 'setsid';
            $siteId = $site->id;
            [$code] = Proc::run(
                array_merge([$setsid, 'timeout', '--kill-after=10', $timeout . 'm', $php, 'artisan'], self::argv($args)),
                $dir,
                $vars,
                static fn (string $line) => $log->line($line),
                0,
                function (int $pid) use ($siteId, $id): void {
                    $s = State::update($this->ud, $siteId, static function (array $s) use ($id, $pid): array {
                        if (($s['command_running']['id'] ?? null) === $id) {
                            $s['command_running']['pgid'] = $pid;
                        }
                        return $s;
                    });
                    if (!empty($s['command_running']['stop_requested']) && $pid > 1) {
                        @posix_kill(-$pid, 15);
                    }
                },
            );
            $stopped = !empty(State::read($this->ud, $site->id)['command_running']['stop_requested']);
            $fields['exit_code'] = $code;
            if ($stopped) {
                $fields['status'] = 'stopped';
                $fields['error'] = 'Stopped.';
            } elseif ($code === 0) {
                $fields['status'] = 'success';
            } elseif ($code === 124 || $code === 137) {
                $fields['status'] = 'timed_out';
                $fields['error'] = "The command timed out after {$timeout} minutes.";
            } else {
                $fields['error'] = "The command failed with exit code {$code}"
                    . ($code === 127 ? ' (a program was not found).' : '.');
            }
        } catch (\Throwable $e) {
            $fields['error'] = $e->getMessage();
            $fields['status'] = $stopRequested ? 'stopped' : 'failed';
        }
        if ($fields['error'] !== null && $fields['status'] !== 'stopped') {
            $log->line('ERROR: ' . $fields['error']);
        }
        $log->line('Finished: ' . $fields['status'] . ' in ' . gd_duration(time() - $started));
        $log->close();
        $this->finish($site->id, $id, $fields);
        return $fields['status'];
    }

    private function finish(string $siteId, string $id, array $fields): void
    {
        $fields += ['finished_at' => time()];
        State::update($this->ud, $siteId, static function (array $s) use ($id, $fields): array {
            foreach ($s['commands'] as $i => $c) {
                if (($c['id'] ?? null) === $id) {
                    $s['commands'][$i] = array_replace($c, $fields);
                }
            }
            if (($s['command_running']['id'] ?? null) === $id) {
                $s['command_running'] = null;
            }
            return $s;
        });
    }

    /** Cap the command history and delete the logs of dropped entries. */
    private function prune(string $siteId, array $s): array
    {
        if (count($s['commands']) <= self::HISTORY_LIMIT) {
            return $s;
        }
        foreach (array_slice($s['commands'], self::HISTORY_LIMIT) as $old) {
            try {
                @unlink($this->ud->logFile($siteId, (string) ($old['id'] ?? '')));
            } catch (\InvalidArgumentException) {
            }
        }
        $s['commands'] = array_slice($s['commands'], 0, self::HISTORY_LIMIT);
        return $s;
    }

    /** The command entry with this id, or null. */
    public static function entry(array $state, string $id): ?array
    {
        foreach ($state['commands'] as $c) {
            if (($c['id'] ?? null) === $id) {
                return $c;
            }
        }
        return null;
    }
}
