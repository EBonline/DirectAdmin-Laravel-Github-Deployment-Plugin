#!/bin/sh
# Laravel Github deploy — run as root by the Plugin Manager on uninstall.
# Deployed sites and users' ~/.laravel-github-deploy directories are left untouched; the queue
# workers the plugin runs are stopped and their systemd units or Supervisor programs removed.
PLUGIN_DIR=$(cd "$(dirname "$0")/.." && pwd -P)
PHP=/usr/local/bin/php
rm -f /etc/cron.d/laravel_github_deploy
if [ -x "$PHP" ] && [ -f "$PLUGIN_DIR/bin/queue-workers.php" ]; then
    "$PHP" -c "$PLUGIN_DIR/php.ini" "$PLUGIN_DIR/bin/queue-workers.php" --remove-all \
        || echo "WARNING: not every queue worker could be removed; look for lgd-* units (systemctl list-units 'lgd-*') or programs (supervisorctl status)."
fi
echo "Laravel Github deploy uninstalled. Deployed sites keep running; users' ~/.laravel-github-deploy folders were not removed."
exit 0
