<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * Queue workers as systemd template units: /etc/systemd/system/<unit>@.service, one
 * instance per process (<unit>@1.service …), enabled so they start at boot.
 */
final class SystemdBackend extends WorkerBackend
{
    public function name(): string
    {
        return 'systemd';
    }

    public function problem(): ?string
    {
        if ($this->env->testMode) {
            return null;
        }
        if (self::binary() === null) {
            return 'systemctl was not found.';
        }
        return is_dir($this->env->systemdUnitDir()) ? null : $this->env->systemdUnitDir() . ' does not exist.';
    }

    public static function binary(): ?string
    {
        return Proc::which(['/usr/bin/systemctl', '/bin/systemctl']);
    }

    public function file(string $unit): string
    {
        return $this->env->systemdUnitDir() . '/' . $unit . '@.service';
    }

    public function render(array $spec): string
    {
        $command = self::commandLine($spec);
        return implode("\n", [
            '# ' . self::HEADER,
            "# user={$spec['user']} site={$spec['site']} group={$spec['name']}",
            '[Unit]',
            "Description=Laravel queue worker {$spec['user']}/{$spec['site']}/{$spec['name']} #%i",
            'After=network.target',
            '',
            '[Service]',
            'Type=simple',
            "User={$spec['user']}",
            "Group={$spec['unix_group']}",
            "ExecStart={$command}",
            'Restart=always',
            'RestartSec=5',
            'KillMode=mixed',
            'KillSignal=SIGTERM',
            "TimeoutStopSec={$spec['stop_wait']}",
            '',
            '[Install]',
            'WantedBy=multi-user.target',
            '',
        ]);
    }

    public function apply(array $desired, array $previous): array
    {
        $errors = $this->remove(array_diff_key($previous, $desired));
        $written = false;
        foreach ($desired as $unit => $spec) {
            if (($previous[$unit]['hash'] ?? null) !== $spec['hash'] || !is_file($this->file($unit))) {
                try {
                    $this->writeFile($this->file($unit), $this->render($spec));
                    $written = true;
                } catch (\Throwable $e) {
                    $errors[] = "{$unit}: " . $e->getMessage();
                }
            }
        }
        if ($written) {
            $errors = [...$errors, ...$this->run(['daemon-reload'])];
        }
        foreach ($desired as $unit => $spec) {
            $n = (int) $spec['processes'];
            $before = (int) ($previous[$unit]['processes'] ?? 0);
            $instances = self::instances($unit, self::numbers(1, $n));
            if (isset($previous[$unit]) && $previous[$unit]['hash'] !== $spec['hash']) {
                // Changed settings: restart the running ones (queue:work finishes its job on SIGTERM).
                $errors = [...$errors, ...$this->run(['enable', ...$instances]), ...$this->run(['restart', ...$instances])];
            } else {
                // New, or unchanged: enable and start what is not running (idempotent).
                $errors = [...$errors, ...$this->run(['enable', '--now', ...$instances])];
            }
            if ($before > $n) {
                $errors = [...$errors, ...$this->run(['disable', '--now', ...self::instances($unit, self::numbers($n + 1, $before))])];
            }
        }
        return $errors;
    }

    public function remove(array $units): array
    {
        if ($units === []) {
            return [];
        }
        $errors = [];
        $instances = [];
        foreach ($units as $unit => $u) {
            // A unit whose file is gone is no longer known to systemd: nothing to stop.
            if (is_file($this->file($unit))) {
                $instances = [...$instances, ...self::instances($unit, self::numbers(1, max(1, (int) ($u['processes'] ?? 1))))];
            }
        }
        if ($instances !== []) {
            $errors = [...$errors, ...$this->run(['disable', '--now', ...$instances])];
        }
        foreach (array_keys($units) as $unit) {
            $this->deleteFile($this->file($unit));
        }
        $errors = [...$errors, ...$this->run(['daemon-reload'])];
        if ($instances !== []) {
            $this->run(['reset-failed', ...$instances]); // only clears leftovers; fails for units that never failed
        }
        return $errors;
    }

    public function status(array $units): array
    {
        if ($this->env->testMode) {
            return $this->fakeStatus($units);
        }
        $instances = [];
        foreach ($units as $unit => $n) {
            $instances = [...$instances, ...self::instances($unit, self::numbers(1, $n))];
        }
        if ($instances === [] || ($bin = self::binary()) === null) {
            return [];
        }
        [, $out] = Proc::run([$bin, 'show', '--property=Id,ActiveState,SubState,NRestarts,ActiveEnterTimestampMonotonic', '--', ...$instances]);
        $uptime = (float) explode(' ', (string) @file_get_contents('/proc/uptime'))[0];
        $result = [];
        foreach (preg_split('/\n\s*\n/', trim($out)) ?: [] as $block) {
            $p = [];
            foreach (explode("\n", $block) as $line) {
                $kv = explode('=', $line, 2);
                if (count($kv) === 2) {
                    $p[$kv[0]] = $kv[1];
                }
            }
            if (preg_match('/^(.+)@(\d+)\.service$/', $p['Id'] ?? '', $m) !== 1 || !isset($units[$m[1]])) {
                continue;
            }
            $mono = (int) ($p['ActiveEnterTimestampMonotonic'] ?? 0);
            $state = self::state($p['ActiveState'] ?? '', $p['SubState'] ?? '');
            $result[$m[1]][(int) $m[2]] = [
                'state' => $state,
                'since' => $state === 'running' && $mono > 0 && $uptime > 0 ? (int) round(time() - ($uptime - $mono / 1e6)) : null,
                'restarts' => isset($p['NRestarts']) && is_numeric($p['NRestarts']) ? (int) $p['NRestarts'] : null,
            ];
        }
        return $result;
    }

    public function installed(): array
    {
        $out = [];
        foreach (glob($this->env->systemdUnitDir() . '/' . QueueWorkers::PREFIX . '*@.service') ?: [] as $file) {
            if (str_contains((string) @file_get_contents($file, false, null, 0, 200), self::HEADER)) {
                $out[] = substr(basename($file), 0, -strlen('@.service'));
            }
        }
        return $out;
    }

    private static function state(string $active, string $sub): string
    {
        return match (true) {
            $active === 'active' => 'running',
            $active === 'activating' && $sub === 'auto-restart' => 'restarting',
            $active === 'activating' => 'starting',
            $active === 'deactivating' => 'stopping',
            $active === 'failed' => 'failed',
            $active === 'inactive' => 'stopped',
            default => 'unknown',
        };
    }

    /** @return list<string> */
    private static function instances(string $unit, array $numbers): array
    {
        return array_map(static fn (int $i): string => "{$unit}@{$i}.service", $numbers);
    }

    /** @return list<string> errors */
    private function run(array $args): array
    {
        $bin = $this->env->testMode ? 'systemctl' : self::binary();
        if ($bin === null) {
            return ['systemctl was not found.'];
        }
        [$code, $out] = $this->ctl($bin, $args);
        return $code === 0 ? [] : ['systemctl ' . $args[0] . ' failed: ' . trim(substr($out, 0, 500))];
    }
}
