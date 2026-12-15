#!/bin/sh
# Laravel Github deploy: one Laravel queue worker process. systemd or Supervisor starts it AS THE
# USER, with a clean environment (see QueueWorkers); it refuses to run as root.
#
#   queue-worker.sh <base path> <php binary> <log name> [queue:work arguments ...]
#
# It works in <base path>/current, resolved at every start, so after `php artisan queue:restart`
# (the $RESTART_QUEUES() step of a deployment) the process manager starts it in the new release.
# Output goes to ~/.laravel-github-deploy/workers/<log name>.log, written by the user: the
# process manager would open its log files as root.
set -u
[ "$#" -ge 3 ] || { echo "usage: queue-worker.sh <base> <php> <log name> [args]" >&2; exit 64; }
[ "$(id -u)" != 0 ] || { echo "queue-worker.sh must not run as root" >&2; exit 1; }
base=$1
php=$2
name=$3
shift 3

umask 077
dir="$HOME/.laravel-github-deploy/workers"
mkdir -p "$dir" || exit 1
log="$dir/$name.log"
# Keep about 5 MiB: rotate when a process starts (and after every --max-time restart).
if [ -f "$log" ] && [ "$(wc -c <"$log")" -gt 5242880 ]; then
    mv -f "$log" "$log.1"
fi

stamp() { date '+%Y-%m-%d %H:%M:%S'; }
if ! cd "$base/current" 2>/dev/null || [ ! -f artisan ]; then
    echo "[$(stamp)] $base/current/artisan not found: is the site deployed?" >>"$log"
    exit 1
fi
echo "[$(stamp)] Starting php artisan queue:work $* in $(pwd -P)" >>"$log"
exec "$php" artisan queue:work "$@" --no-interaction >>"$log" 2>&1
