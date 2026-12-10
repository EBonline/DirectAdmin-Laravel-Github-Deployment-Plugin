# Admin settings

[← README](../README.md)

**Admin → Laravel Github deploy** has these settings:

| Setting | Default |
|---|---|
| Check GitHub every | 5 minutes |
| Deploy timeout | 15 minutes |
| Default releases to keep | 5 |
| Maximum releases a user may keep | 20 |
| Users processed in parallel | 4 |
| Reload PHP-FPM after activation | on |
| Node.js binary for deploy scripts | empty (from `PATH`) |
| npm binary for deploy scripts | empty (next to the Node.js binary, else from `PATH`) |
| Who may use Laravel Github deploy | users with SSH access |

- **Deploy timeout** also applies to [Artisan commands](artisan.md).
- **Reload PHP-FPM after activation** is a graceful `systemctl reload php-fpmXY` for the site's PHP version. It clears PHP's realpath cache so the new release is served immediately instead of after up to 2 minutes.
- **Who may use Laravel Github deploy** can be: users with SSH access (default), all users, or an allow list.
- **Node.js and npm binaries** override what deploy scripts find on `PATH`, for example `/opt/alt/alt-nodejs22/root/usr/bin/node` on CloudLinux.
  - Each user gets `node`, `npm` and `npx` symlinks to them in `~/.laravel-github-deploy/node-bin/`, which comes right after the PHP directory on the deploy `PATH`. The files may have any name (`node-22` finds `npm-22` and `npx-22` next to it).
  - When you save, the plugin runs the binaries. They must be executable by other users, and Node.js must be 22 or newer. npm is tested against that Node.js. Saving is refused with a field error otherwise.
  - A deploy script that changes `PATH` itself (for example with nvm) still uses its own Node.js.
  - The deploy log names the override, and the *Diagnostics* card checks the configured paths. Unlike the automatic Node.js and npm rows, these count as problems when they break.
- **Per-user allow/deny overrides** take precedence over the policy. They are stored in `data/access/<user>`, a directory with mode 0711 so users can only look up their own name.

A deploy script runs arbitrary commands as its user. That is why the default policy only allows accounts that already have SSH access. On CloudLinux/CageFS, note that `runuser` from root does not enter the user's cage.

## Who owns `data/`

DirectAdmin runs admin pages as the account of the admin who is logged in, not as `diradmin`. Those pages save settings in `data/`, so `install.sh` gives `data/` to the main admin account, in this order:

1. the current owner of `data/`, if it is listed in `/usr/local/directadmin/data/admin/admin.list`, so an account you chose by hand stays the owner after updates;
2. the account `da admin` prints;
3. the first account in `admin.list`.

Only that account can change the settings and see every user's sites. Other admin accounts get a read-only notice naming it. To hand the plugin to another admin account, `chown` `data/`, `data/access/`, `data/status/` and the files in them to that account, then run `install.sh` again.

## Files

| Path | Contents |
|---|---|
| `~/.laravel-github-deploy/` (0700) | `sites.json`, `credentials.json`, `state/`, `logs/`, `queue/`, `repos/` (bare caches), `locks/`, `tmp/`, `node-bin/` (links to the admin's Node.js override) |
| `plugin/data/settings.json` | admin settings (owned by the main admin account, like `data/` itself) |
| `plugin/data/access/` | per-user overrides (main admin account, 0711) |
| `plugin/data/status/` | overview data written by root for the main admin account (0750) |
| `plugin/data/run/` | root locks (root, 0700) |
