<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * Queue workers as Supervisor programs: one file per group in Supervisor's include directory
 * (/etc/supervisor/conf.d/<unit>.conf or /etc/supervisord.d/<unit>.ini) with numprocs
 * processes <unit>_01 …
 */
final class SupervisorBackend extends WorkerBackend
{
    public function name(): string
    {
        return 'supervisor';
    }

    public function problem(): ?string
    {
        if ($this->env->testMode) {
            return $this->env->supervisorIncludeDir() === null ? 'Supervisor is not installed.' : null;
        }
        if (self::binary() === null) {
            return 'supervisorctl was not found: install Supervisor first (see "Installing Supervisor" in docs/queue-workers.md).';
        }
        if ($this->env->supervisorIncludeDir() === null) {
            return 'Supervisor\'s include directory (/etc/supervisor/conf.d or /etc/supervisord.d) was not found.';
        }
        return null;
    }

    public static function binary(): ?string
    {
        return Proc::which(['/usr/bin/supervisorctl', '/usr/local/bin/supervisorctl', '/bin/supervisorctl']);
    }

    public function file(string $unit): string
    {
        [$dir, $ext] = $this->env->supervisorIncludeDir() ?? ['/etc/supervisor/conf.d', '.conf'];
        return $dir . '/' . $unit . $ext;
    }

    public function render(array $spec): string
    {
        $command = self::commandLine($spec);
        return implode("\n", [
            '; ' . self::HEADER,
            "; user={$spec['user']} site={$spec['site']} group={$spec['name']}",
            "[program:{$spec['unit']}]",
            "command={$command}",
            'process_name=%(program_name)s_%(process_num)02d',
            "numprocs={$spec['processes']}",
            'numprocs_start=1',
            "user={$spec['user']}",
            'directory=/',
            'autostart=true',
            'autorestart=true',
            'startsecs=1',
            'startretries=10',
            'stopsignal=TERM',
            "stopwaitsecs={$spec['stop_wait']}",
            'stopasgroup=true',
            'killasgroup=true',
            // The wrapper writes the log as the user; Supervisor would open it as root.
            'stdout_logfile=NONE',
            'redirect_stderr=true',
            '',
        ]);
    }

    public function apply(array $desired, array $previous): array
    {
        $errors = [];
        $changed = [];
        foreach (array_diff_key($previous, $desired) as $unit => $_) {
            $this->deleteFile($this->file($unit));
            $changed[] = $unit;
        }
        foreach ($desired as $unit => $spec) {
            if (($previous[$unit]['hash'] ?? null) !== $spec['hash'] || ($previous[$unit]['processes'] ?? null) !== $spec['processes'] || !is_file($this->file($unit))) {
                try {
                    $this->writeFile($this->file($unit), $this->render($spec));
                    $changed[] = $unit;
                } catch (\Throwable $e) {
                    $errors[] = "{$unit}: " . $e->getMessage();
                }
            }
        }
        if ($changed !== []) {
            // update adds new programs, restarts changed ones and removes deleted ones.
            $errors = [...$errors, ...$this->run(['reread']), ...$this->run(['update', ...$changed])];
        }
        return $errors;
    }

    public function remove(array $units): array
    {
        if ($units === []) {
            return [];
        }
        foreach (array_keys($units) as $unit) {
            $this->deleteFile($this->file($unit));
        }
        return [...$this->run(['reread']), ...$this->run(['update', ...array_keys($units)])];
    }

    public function status(array $units): array
    {
        if ($this->env->testMode) {
            return $this->fakeStatus($units);
        }
        if ($units === [] || ($bin = self::binary()) === null) {
            return [];
        }
        // Exits non-zero when any process is not running; the output is what counts.
        [, $out] = Proc::run([$bin, 'status']);
        $result = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/^(\S+):\S+_(\d+)\s+([A-Z]+)\b(.*)$/', trim($line), $m) !== 1 || !isset($units[$m[1]])) {
                continue;
            }
            $state = self::state($m[3]);
            $since = null;
            if ($state === 'running' && preg_match('/uptime (?:(\d+) days?, )?(\d+):(\d\d):(\d\d)/', $m[4], $u) === 1) {
                $since = time() - ((int) $u[1] * 86400 + (int) $u[2] * 3600 + (int) $u[3] * 60 + (int) $u[4]);
            }
            $result[$m[1]][(int) $m[2]] = ['state' => $state, 'since' => $since, 'restarts' => null];
        }
        return $result;
    }

    public function installed(): array
    {
        $dir = $this->env->supervisorIncludeDir();
        if ($dir === null) {
            return [];
        }
        $out = [];
        foreach (glob($dir[0] . '/' . QueueWorkers::PREFIX . '*' . $dir[1]) ?: [] as $file) {
            if (str_contains((string) @file_get_contents($file, false, null, 0, 200), self::HEADER)) {
                $out[] = substr(basename($file), 0, -strlen($dir[1]));
            }
        }
        return $out;
    }

    private static function state(string $s): string
    {
        return match ($s) {
            'RUNNING' => 'running',
            'STARTING' => 'starting',
            'BACKOFF' => 'restarting',
            'STOPPING' => 'stopping',
            'STOPPED', 'EXITED' => 'stopped',
            'FATAL' => 'failed',
            default => 'unknown',
        };
    }

    /** @return list<string> errors */
    private function run(array $args): array
    {
        $bin = $this->env->testMode ? 'supervisorctl' : self::binary();
        if ($bin === null) {
            return ['supervisorctl was not found.'];
        }
        [$code, $out] = $this->ctl($bin, $args);
        // `update` reports per program and exits 0 on most problems; look at the text too.
        $failed = $code !== 0 || preg_match('/\b(ERROR|error:)/', $out) === 1;
        return $failed ? ['supervisorctl ' . $args[0] . ' failed: ' . trim(substr($out, 0, 500))] : [];
    }
}
