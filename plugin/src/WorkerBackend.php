<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * The process manager that runs queue workers as their user: systemd or Supervisor. Runs as
 * root, from QueueWorkers. A spec (see QueueWorkers::build()) has been validated in full
 * before it gets here; render() still refuses anything outside the safe character set.
 *
 * Spec: unit, user, unix_group, site, name, processes, stop_wait, command (list<string>),
 * hash (of the rendered file).
 */
abstract class WorkerBackend
{
    /** Every token of a worker's command line, and every name in a unit or program. */
    public const SAFE_TOKEN = '~^[A-Za-z0-9_./=:,+@-]+$~';

    public const HEADER = 'Managed by Laravel Github deploy: do not edit, changes are overwritten.';

    public function __construct(protected Env $env)
    {
    }

    public static function for(Env $env, string $name): ?self
    {
        return match ($name) {
            'systemd' => new SystemdBackend($env),
            'supervisor' => new SupervisorBackend($env),
            default => null,
        };
    }

    abstract public function name(): string;

    /** Why this backend cannot be used on this server, or null when it can. */
    abstract public function problem(): ?string;

    /** The unit or program file for a spec. */
    abstract public function render(array $spec): string;

    /**
     * Bring the units of one user to $desired.
     *
     * @param array<string,array> $desired unit => spec
     * @param array<string,array{processes:int,hash:string}> $previous unit => what was applied before
     * @return list<string> errors
     */
    abstract public function apply(array $desired, array $previous): array;

    /**
     * Stop and delete units.
     *
     * @param array<string,array{processes:int}> $units
     * @return list<string> errors
     */
    abstract public function remove(array $units): array;

    /**
     * The state of every process of the given units.
     *
     * @param array<string,int> $units unit => processes
     * @return array<string,array<int,array{state:string,since:?int,restarts:?int}>> unit => process number (1…) => state
     */
    abstract public function status(array $units): array;

    /** Where the unit or program file of a unit lives. */
    abstract public function file(string $unit): string;

    /** Files this backend wrote, found on disk (unit names), for the removal of strays. */
    abstract public function installed(): array;

    /**
     * Run systemctl or supervisorctl. In test mode nothing runs: the command is appended to
     * the GIT_DEPLOY_WORKERS_CTL_LOG file and succeeds with no output.
     *
     * @param list<string> $args
     * @return array{0:int,1:string}
     */
    protected function ctl(string $binary, array $args): array
    {
        if ($this->env->testMode) {
            $log = $this->env->workersCtlLog();
            if ($log !== null) {
                file_put_contents($log, basename($binary) . ' ' . implode(' ', $args) . "\n", FILE_APPEND);
            }
            return [0, ''];
        }
        return Proc::run([$binary, ...$args]);
    }

    /** Write a unit file as root, never through a symbolic link. */
    protected function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (is_link($dir) || is_link($path)) {
            throw new \RuntimeException("{$path} or its directory is a symbolic link");
        }
        Fs::ensureDir($dir, 0755);
        Fs::writeAtomic($path, $contents, 0644);
    }

    protected function deleteFile(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }

    /** The command line of a spec, refusing anything a unit or program file could misread. */
    protected static function commandLine(array $spec): string
    {
        foreach ($spec['command'] as $token) {
            if (!is_string($token) || preg_match(self::SAFE_TOKEN, $token) !== 1) {
                throw new \InvalidArgumentException('Unsafe value in a worker command line.');
            }
        }
        foreach (['unit', 'user', 'unix_group', 'site', 'name'] as $key) {
            if (preg_match(self::SAFE_TOKEN, (string) $spec[$key]) !== 1) {
                throw new \InvalidArgumentException("Unsafe {$key} for a worker.");
            }
        }
        return implode(' ', $spec['command']);
    }

    /** Test mode: a unit whose file exists counts as running. */
    protected function fakeStatus(array $units): array
    {
        $out = [];
        foreach ($units as $unit => $processes) {
            $running = is_file($this->file($unit));
            for ($i = 1; $i <= $processes; $i++) {
                $out[$unit][$i] = ['state' => $running ? 'running' : 'stopped', 'since' => $running ? time() : null, 'restarts' => 0];
            }
        }
        return $out;
    }

    /** @return list<int> */
    protected static function numbers(int $from, int $to): array
    {
        return $to >= $from ? range($from, $to) : [];
    }
}
