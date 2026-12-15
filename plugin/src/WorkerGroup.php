<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * One group of Laravel queue workers of a site (`php artisan queue:work` × processes), as
 * stored in sites.json. The same rules apply when the user saves the form and when root
 * turns the runner's report into systemd units or Supervisor programs, so a value that
 * reaches a unit file has passed exactly these checks. Every value that ends up in a
 * command line is limited to characters that mean nothing to systemd, Supervisor or a
 * shell: no whitespace, %, $, ;, quotes or backslashes.
 */
final class WorkerGroup
{
    public const MAX_PER_SITE = 5;
    public const MAX_QUEUES = 10;
    /** Upper bound per group; the admin's max_worker_processes limits the total per user. */
    public const MAX_PROCESSES = 32;

    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,19}$/';
    public const CONNECTION_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    public const QUEUE_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';

    public const DEFAULTS = [
        'name' => 'default',
        'enabled' => true,
        'connection' => '',   // '' = the app's default connection (QUEUE_CONNECTION)
        'queues' => '',       // '' = the connection's default queue
        'processes' => 1,
        'tries' => 3,
        'timeout' => 60,
        'sleep' => 3,
        'max_time' => 3600,
        'memory' => 128,
        'backoff' => 0,
    ];

    /** Numeric fields: [min, max, queue:work option]. */
    public const NUMBERS = [
        'processes' => [1, self::MAX_PROCESSES, null],
        'tries' => [0, 100, '--tries'],
        'timeout' => [0, 86400, '--timeout'],
        'sleep' => [0, 60, '--sleep'],
        'max_time' => [0, 86400, '--max-time'],
        'memory' => [32, 4096, '--memory'],
        'backoff' => [0, 3600, '--backoff'],
    ];

    /**
     * Validate one group as posted by the form.
     *
     * @return array{0:array,1:array<string,string>} the clean group and errors per field
     */
    public static function validate(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $g = self::DEFAULTS;
        $errors = [];

        $name = strtolower(trim(self::scalar($raw['name'] ?? '')));
        $g['name'] = $name;
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            $errors['name'] = 'Use 1–20 lowercase letters, digits and dashes, for example default.';
        }

        $g['enabled'] = filter_var($raw['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $connection = trim(self::scalar($raw['connection'] ?? ''));
        $g['connection'] = $connection;
        if ($connection !== '' && preg_match(self::CONNECTION_PATTERN, $connection) !== 1) {
            $errors['connection'] = 'Use the name of a connection in config/queue.php, such as redis or database, or leave it empty for the default.';
        }

        $queues = self::splitQueues(self::scalar($raw['queues'] ?? ''));
        $g['queues'] = implode(',', $queues);
        foreach ($queues as $q) {
            if (preg_match(self::QUEUE_PATTERN, $q) !== 1) {
                $errors['queues'] = "Invalid queue name: {$q}. Use letters, digits and . _ : -";
                break;
            }
        }
        if (!isset($errors['queues']) && count($queues) > self::MAX_QUEUES) {
            $errors['queues'] = 'At most ' . self::MAX_QUEUES . ' queues.';
        }

        foreach (self::NUMBERS as $key => [$min, $max]) {
            $value = $raw[$key] ?? self::DEFAULTS[$key];
            if (!is_numeric($value) || (string) (int) $value !== trim((string) $value) || (int) $value < $min || (int) $value > $max) {
                $errors[$key] = "Choose a number between {$min} and {$max}.";
                continue;
            }
            $g[$key] = (int) $value;
        }
        return [$g, $errors];
    }

    /** The group if it is valid as a whole, else null. Used on load and by root. */
    public static function clean(mixed $raw): ?array
    {
        [$g, $errors] = self::validate($raw);
        return $errors === [] ? $g : null;
    }

    /**
     * Valid groups of a site, with unique names, at most MAX_PER_SITE.
     *
     * @return list<array>
     */
    public static function cleanList(mixed $raw): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($raw) ? array_values($raw) : [] as $item) {
            $g = self::clean($item);
            if ($g === null || isset($seen[$g['name']])) {
                continue;
            }
            $seen[$g['name']] = true;
            $out[] = $g;
            if (count($out) === self::MAX_PER_SITE) {
                break;
            }
        }
        return $out;
    }

    /**
     * Arguments after `php artisan queue:work`.
     *
     * @return list<string>
     */
    public static function arguments(array $g): array
    {
        $args = [];
        if ($g['connection'] !== '') {
            $args[] = $g['connection'];
        }
        if ($g['queues'] !== '') {
            $args[] = '--queue=' . $g['queues'];
        }
        foreach (self::NUMBERS as $key => [, , $option]) {
            if ($option !== null) {
                $args[] = $option . '=' . $g[$key];
            }
        }
        return $args;
    }

    /** How long a stopping worker gets to finish its job before it is killed (seconds). */
    public static function stopWait(array $g): int
    {
        return $g['timeout'] > 0 ? $g['timeout'] + 30 : 600;
    }

    /** Processes of the enabled groups. */
    public static function processes(array $groups): int
    {
        $n = 0;
        foreach ($groups as $g) {
            if (!empty($g['enabled'])) {
                $n += (int) $g['processes'];
            }
        }
        return $n;
    }

    /** @return list<string> */
    private static function splitQueues(string $input): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $input) ?: [] as $q) {
            if ($q !== '' && !in_array($q, $out, true)) {
                $out[] = $q;
            }
        }
        return $out;
    }

    private static function scalar(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }
}
