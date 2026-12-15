# Queue workers

[← README](../README.md)

The plugin can keep a site's Laravel queue workers (`php artisan queue:work`) running. Workers run as the user, in the live release. The server's process manager, **systemd** or **Supervisor**, restarts them when they stop, and starts them again at boot.

The admin chooses the process manager once, for the whole server. Users only see *queue workers*.

## For admins

Under **Admin → Laravel Github deploy → Settings → Queue workers** there are two settings:

| Setting | Default |
|---|---|
| Run queue workers with | Off |
| Worker processes per user | 4 (0–64, all of a user's sites together) |

- **Off** is the default, so an updated server behaves as before: users run their own workers, for example with a Supervisor configuration you set up for them.
- **systemd** is on every DirectAdmin server and needs nothing installed.
- **Supervisor** can only be chosen when `supervisorctl` and Supervisor's include directory are found. The include directory is `/etc/supervisor/conf.d` on Debian and Ubuntu, and `/etc/supervisord.d` on RHEL and AlmaLinux. DirectAdmin does not install Supervisor; see [Installing Supervisor](#installing-supervisor).
- Each worker process keeps the application in memory, often 50–150 MB. The per-user limit counts every enabled process on every site of the user.

**Switching** from one process manager to the other stops the plugin's workers under the old one, then starts them under the new one within a few minutes. **Off** stops them. The admin page asks for confirmation first. Running jobs get the group's *timeout* plus 30 seconds to finish.

The *Diagnostics* card shows how many worker processes run, and any group that keeps failing. The *All sites* table gets a *Workers* column.

### Installing Supervisor

You only need Supervisor if you want to choose it over systemd. DirectAdmin and CustomBuild don't install it, but your operating system's package manager does. Run these steps as root.

**AlmaLinux, Rocky Linux, CloudLinux 8 and 9** take Supervisor from EPEL:

```sh
dnf install -y epel-release
dnf install -y supervisor
systemctl enable --now supervisord
```

- If `dnf` reports missing dependencies, enable the CodeReady Builder repository and try again: `dnf config-manager --set-enabled crb` on version 9, or `dnf config-manager --set-enabled powertools` on version 8.
- The main configuration is `/etc/supervisord.conf`. Its `[include]` section must list `supervisord.d/*.ini`, which it does by default.

**Debian and Ubuntu:**

```sh
apt-get update
apt-get install -y supervisor
systemctl enable --now supervisor
```

- The main configuration is `/etc/supervisor/supervisord.conf`. Its `[include]` section must list `/etc/supervisor/conf.d/*.conf`, which it does by default.

**Check that it works:**

```sh
systemctl status supervisord   # Debian, Ubuntu: systemctl status supervisor
supervisorctl status           # an empty list and no error
ls -d /etc/supervisord.d /etc/supervisor/conf.d 2>/dev/null
```

Then open **Admin → Laravel Github deploy**. The *Diagnostics* card shows a *Supervisor* row with `supervisorctl` and the include directory. Choose **Supervisor** under *Run queue workers with* and save. There is no need to restart DirectAdmin or reinstall the plugin.

Notes:

- **Use the package, not `pip install supervisor`.** A pip installation has no include directory and no service, so the plugin cannot find it. If you already run Supervisor that way, make sure `supervisorctl` is in `/usr/bin` or `/usr/local/bin`, create `/etc/supervisor/conf.d`, and add it to the `[include]` section of your `supervisord.conf`.
- **Supervisor must run as root**, as the packages set it up. It starts each worker as its user (`user=` in the program file), and only root can do that.
- **Leave the web interface off.** The packages keep `[inet_http_server]` disabled, and the plugin does not need it: it uses `supervisorctl` through Supervisor's local socket.
- Supervisor starts at boot, and with it every worker, because the plugin's programs have `autostart=true`.

### What the plugin creates

For each worker group of a site it creates one of these:

- **systemd:** a template unit `/etc/systemd/system/lgd-<user>-<site>-<group>-<hash>@.service`, with one enabled instance per process (`…@1.service`, `…@2.service`). Check them with `systemctl list-units 'lgd-*'`.
- **Supervisor:** a program file `lgd-<user>-<site>-<group>-<hash>.conf` (or `.ini`) with `numprocs` processes. Check them with `supervisorctl status`.

The files start with a *Managed by Laravel Github deploy* line. Don't edit them: the plugin overwrites them when the settings change.

The command they run is:

```
/usr/bin/env -i HOME=… USER=… PATH=/usr/local/bin:/usr/bin:/bin LANG=C.UTF-8 \
  /bin/sh <plugin>/bin/queue-worker.sh <base path> <site PHP> <site>-<group> --queue=… --tries=… …
```

`bin/queue-worker.sh` runs as the user:

1. It changes to `<base path>/current`.
2. It appends its output to `~/.laravel-github-deploy/workers/<site>-<group>.log`, which is rotated at 5 MiB when a process starts.
3. It runs `php artisan queue:work`.

The log is written by the user's own process, because systemd's `append:` and Supervisor's `stdout_logfile` would open it as root.

### When workers stop

The root cron job runs every minute and keeps the workers in step. Workers are stopped and their units or programs removed when any of these happens:

- the user turns a group off or removes it, or removes the site;
- the user may no longer use the plugin: the policy or an override changed, the account is suspended or deleted, or it has no sites left;
- the admin turns workers off or switches the process manager;
- the plugin is **uninstalled**: `scripts/uninstall.sh` runs `bin/queue-workers.php --remove-all`.

**Deactivating** the plugin in the Plugin Manager stops the cron job, but workers that are already running keep running.

### Security

The worker settings live in the user's `sites.json`, and root never reads that file.

- The settings reach root as the output of `runner.php --workers`, which runs as the user.
- Root checks every value again before it writes a unit:
  - names, connections and queues are limited to letters, digits and `. _ : -`;
  - numbers must be within their ranges;
  - the PHP binary must come from the installed CustomBuild versions;
  - the base path must be inside the user's home directory.
- Nothing that systemd, Supervisor or a shell would interpret can reach a unit file: no whitespace, `%`, `$`, `;`, quotes or backslashes.
- The worker runs as the user, with the user's primary group.
- As with `runuser`, workers do not enter the user's CageFS on CloudLinux.

## For users

When the admin has turned workers on, the site settings get a **Queue workers** card. Add a group for each set of queues that needs its own workers. A site can have up to 5 groups. Each group has these settings:

| Setting | Default | `queue:work` option |
|---|---|---|
| Name | `default` | used in the unit name and the log file name |
| Processes | 1 | the number of workers |
| Connection | empty: `QUEUE_CONNECTION` | first argument |
| Queues | empty: the connection's default queue | `--queue=high,default` |
| Tries | 3 | `--tries` (0 = unlimited) |
| Timeout | 60 s | `--timeout`; keep it below `retry_after` in `config/queue.php` |
| Sleep | 3 s | `--sleep` |
| Restart after | 3600 s | `--max-time` (0 = never) |
| Memory limit | 128 MB | `--memory` |
| Backoff | 0 s | `--backoff` |

Changes apply within a minute. Until then the site page shows *Applying…*.

The site page's **Queue workers** card shows each group's state (*Running 2/2*, *Restarting*, *Failed*, *Not started* and why) and the end of its log. **Restart workers** runs `php artisan queue:restart` like any [Artisan command](artisan.md). Each worker finishes its current job and exits, and the process manager starts it again.

Workers wait for the first deployment. After that, they move to each new release when the deploy script runs `$RESTART_QUEUES()`, which is part of the default script. Without it, workers keep running the old release until they restart. They also keep their old configuration after an `.env` change until you press **Restart workers**.

### Moving from your own Supervisor configuration

Add the groups in the site settings first. Once the site page shows them running, remove your own Supervisor program (or ask your admin to), so the same queues are not worked twice.
