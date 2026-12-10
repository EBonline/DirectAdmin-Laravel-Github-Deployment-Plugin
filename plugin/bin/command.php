<?php

declare(strict_types=1);

// Runs AS THE USER: started detached by the user API (Artisan::start()) to run one
// recorded Artisan command of a site. Usage: php -c ../php.ini command.php <site> <command id>

require dirname(__DIR__) . '/src/bootstrap.php';

use GitDeploy\Artisan;
use GitDeploy\Env;
use GitDeploy\Settings;
use GitDeploy\Sites;
use GitDeploy\UserData;

try {
    if (posix_geteuid() === 0) {
        throw new RuntimeException('command.php must not run as root');
    }
    [$siteId, $id] = [(string) ($argv[1] ?? ''), (string) ($argv[2] ?? '')];
    $ud = UserData::current();
    @chdir($ud->home);
    $site = preg_match(UserData::ID_PATTERN, $siteId) === 1 ? (new Sites($ud))->get($siteId) : null;
    if ($site === null || preg_match('/^cmd-[0-9]{14}(-[0-9]+)?$/', $id) !== 1) {
        throw new RuntimeException('Unknown site or command');
    }
    $env = Env::detect();
    echo (new Artisan($env, $ud, Settings::load($env)))->execute($site, $id), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
