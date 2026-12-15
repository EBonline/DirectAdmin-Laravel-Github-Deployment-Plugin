<?php

declare(strict_types=1);

// Root: manage the queue workers this plugin created (QueueWorkers).
//   --remove-all   stop and remove every one of them (scripts/uninstall.sh)
// The dispatcher keeps them in step every minute; this is only for uninstalling.

require dirname(__DIR__) . '/src/bootstrap.php';

use GitDeploy\Env;
use GitDeploy\QueueWorkers;

$opts = getopt('', ['remove-all']);
$env = Env::detect();
if (!$env->testMode && posix_geteuid() !== 0) {
    fwrite(STDERR, "queue-workers.php must run as root\n");
    exit(1);
}
if (!isset($opts['remove-all'])) {
    fwrite(STDERR, "Usage: queue-workers.php --remove-all\n");
    exit(2);
}
try {
    $errors = (new QueueWorkers($env))->removeAll();
    foreach ($errors as $e) {
        fwrite(STDERR, $e . "\n");
    }
    exit($errors === [] ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
