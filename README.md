# Laravel Github deploy for DirectAdmin

Forge-style zero-downtime deployments from GitHub, managed by DirectAdmin users themselves.

Each site follows a branch, GitHub pre-releases or GitHub releases. The plugin builds every new version next to the live one and switches over only when the whole deploy script has succeeded. Users manage their own sites in DirectAdmin; admins decide who may use it.

## Requirements

- DirectAdmin with the Evolution skin (other skins work through the `hooks/*_txt.html` menu links). The plugin follows Evolution's Light/Dark/Auto setting, and switches live when the mode changes. Other skins show the light theme.
- Linux with `runuser`, `timeout` and `setsid` (util-linux / coreutils).
- PHP 8.3 or newer at `/usr/local/bin/php` (CustomBuild), with the curl and posix extensions. The plugin runs PHP with its own `php.ini`, so `disable_functions` hardening in the server's php.ini does not affect it.
- git 2.31 or newer.
- Outbound HTTPS to `api.github.com` and `github.com`, and to `hooks.slack.com` for Slack notifications (optional).
- Composer is used from `/usr/local/bin/composer`. If it is missing, `install.sh` downloads `composer.phar` and verifies its SHA-256.
- Supervisor, *optional*: only when the admin chooses it to run queue workers instead of systemd. See [Installing Supervisor](docs/queue-workers.md#installing-supervisor).
- Node.js 22 or newer with npm, *optional*: only for apps that build frontend assets during the deploy. It can be installed system-wide, set by the admin, or installed per user with nvm. See [Node.js](docs/deploy-scripts.md#nodejs).

## Installing

In DirectAdmin go to **Admin → Plugin Manager → Add plugin** and add the latest release from this URL:

```
https://raw.githubusercontent.com/EBonline/DirectAdmin-Laravel-Github-Deployment-Plugin/refs/heads/dist/laravel_github_deploy.tar.gz
```

Then install and activate it. The Plugin Manager asks for your admin login password. Servers installed this way can be updated from the Plugin Manager (see [Updating](#updating)).

Instead of the URL, you can upload `laravel_github_deploy.tar.gz` from a [GitHub release](https://github.com/EBonline/DirectAdmin-Laravel-Github-Deployment-Plugin/releases), or [build it yourself](CONTRIBUTING.md#building-the-package). Upload the file under exactly that name. The Plugin Manager can name the plugin folder, and therefore its URLs, after the uploaded file. The plugin works from any folder name, but `laravel_github_deploy.tar.gz` gives the expected `/CMD_PLUGINS/laravel_github_deploy`.

The Plugin Manager runs `scripts/install.sh` as root. The script:

- checks PHP, its extensions, git, `runuser` and `timeout`;
- creates `data/` and gives it to the main DirectAdmin admin account (see [Who owns `data/`](docs/admin-settings.md#who-owns-data));
- installs Composer if needed;
- writes `/etc/cron.d/laravel_github_deploy`.

Re-running `scripts/install.sh` is safe. `update.sh` runs it after updates, and `data/` is kept.

## After installing (admin)

Open **Admin → Laravel Github deploy** and check the *Diagnostics* card. Everything should be green, and *Last cron run* should show a time within the last minute.

### First checks

The DirectAdmin documentation says plugin scripts run as *"the DirectAdmin/UNIX user account that triggered the request"*, and the plugin relies on that. On a new server, confirm the following:

1. **Admin → Laravel Github deploy:** *Admin scripts run as* shows your admin account (for example `admin`), and the data directory is *writable*. If the page says the data directory belongs to another account, run the install command it shows as root.
2. **User → Laravel Github deploy:** the page loads. If it says *"Plugin scripts run as …"*, DirectAdmin is not running user scripts as the user.
3. Save a deploy script that contains `&`, `<`, quotes and `$`, then reopen the site settings. It must be unchanged. If saving shows *"The request arrived without its data"*, DirectAdmin is not passing POST data to `api.raw`.
4. Press **Deploy now**. The site page shows *Queued*, then *Deploying* with a running timer and the end of the log, and a notification when it is done. While deploying, the log page follows the output every 1.5 seconds.
5. After the deployment, open **Artisan** on the site page and run `about`. Its output must appear within a few seconds and the command must end as *Done*. If it ends as *Failed* with *The command was interrupted*, DirectAdmin ended the process when the request finished.

### Who may use it

By default, only users with SSH access can use the plugin, because a deploy script runs arbitrary commands as its user. You can change this to all users or an allow list, and allow or deny single users. The other settings (GitHub check interval, deploy timeout, releases to keep, PHP-FPM reload, Node.js binaries) have working defaults. See [Admin settings](docs/admin-settings.md).

## Getting started (DirectAdmin user)

1. **Settings:** add a GitHub [fine-grained personal access token](https://github.com/settings/personal-access-tokens/new).
   - Repository access: only the repositories you deploy.
   - Repository permission: *Contents: Read-only* (*Metadata: Read-only* is added automatically).
   - The token is stored in `~/.laravel-github-deploy/credentials.json` (mode 0600). It is never written into repositories or passed to deploy scripts.
   - A site can use its own token instead of the default.
2. **Add site:**
   - Fill in the domain or subdomain, choose *Testing* (with a branch), *Staging* (pre-releases, optionally only from one branch) or *Production* (releases), and enter the repository as `owner/repo`.
   - Choose the PHP version, [application directory](docs/how-it-works.md#application-directory) (empty, or the repository folder that holds the Laravel application, such as `website`), web directory (`public`), [shared directory](docs/how-it-works.md#shared-directory) (`shared`, or empty for the base path), shared paths (`.env`, `storage`) and the number of releases to keep.
   - Adjust the [deploy script](docs/deploy-scripts.md) if needed.
   - When you save, the plugin checks that the token can read the repository and, for testing sites and staging sites with a branch, that the branch exists.
3. The first deployment starts within a minute.
4. **Edit .env:** fill in the shared `.env` (`shared/.env` by default), for example `APP_KEY` and the database settings, then press **Deploy now**.
5. **The plugin does not touch `public_html`.** Point the domain's document root to `<base>/current/<web dir>`, for example `~/domains/example.com/current/public`. The site page shows the exact path and the lines an administrator pastes into DirectAdmin (see [Changing the document root](docs/document-root.md)). Then press **Check document root**.
6. From then on:
   - **Testing:** push to the branch. The commit is deployed within about 5 minutes.
   - **Staging:** publish a pre-release on GitHub (on the site's branch, if it has one). It is deployed within about 5 minutes.
   - **Production:** publish a release on GitHub. It is deployed within about 5 minutes.
   - **Deploy now**, **Choose a release/commit…** and **Roll back** are queued and start within a minute.
   - Turning **Auto-deploy** off keeps checking GitHub and shows *"New release available"*, but deploys only when you ask.

**Queue workers** can be run by the plugin, under systemd or Supervisor, once the admin turns them on (see [Queue workers](docs/queue-workers.md)). The admin also sets how many processes each user may run. Laravel's scheduler is not managed by the plugin: run it with a DirectAdmin cron job pointing at `current`, for example `cd ~/domains/example.com/current && php artisan schedule:run`.

## Updating

New versions come from GitHub through DirectAdmin's own Plugin Manager. `plugin.conf` points `version_url` and `update_url` at the `dist` branch of this repository, which always holds the latest stable release.

1. **Admin → Plugin Manager** shows when a newer version is available. DirectAdmin caches the check, so a new release can take about 30 minutes to appear. To check right away, restart the server, which has worked. `systemctl restart directadmin` probably does the same, but that is untested. GitHub serves the files with up to 5 minutes of caching, so give a new release a few minutes either way.
2. Press **Update**. DirectAdmin downloads the package, unpacks it over the plugin folder and runs `scripts/update.sh` as root, which runs `install.sh` again.
3. Open **Admin → Laravel Github deploy**. The version next to *Administration* should be the new one, and the *Diagnostics* card should be green.

`data/` (settings and access overrides), users' sites and `~/.laravel-github-deploy` folders, and the cron job are kept. Update while no deployment is running: the files are replaced underneath any plugin process that is running at that moment.

## Uninstalling

- **Removing a site** in the interface deletes its configuration, history, logs and cache. Deployed files (`releases/`, `current`, the shared directory) are left untouched.
- **Uninstalling the plugin** removes the cron job, and stops and removes the queue workers it runs. Deployed sites keep running, and users' `~/.laravel-github-deploy` folders are not removed.

## What it does

- **Testing sites** follow a branch. GitHub is checked every 5 minutes and every new commit is deployed.
- **Staging sites** follow GitHub pre-releases. When a new pre-release is published, its tag is deployed. Full releases and drafts are skipped. Optionally, only pre-releases whose tag is on a given branch are deployed.
- **Production sites** follow GitHub Releases. When a new release is published (not a draft or a pre-release), its tag is deployed.
- Every app runs from `current`, a symlink to a directory in `releases/`. A deploy builds the new release next to the running one. The symlink switches only after the whole deploy script has succeeded. If a step fails, the release is thrown away and the site keeps running. See [Deploy scripts](docs/deploy-scripts.md).
- Rollback to any retained release, deploy a specific release or commit, edit the shared `.env`, and follow a live deploy log.
- Read the app's own Laravel logs (`storage/logs/*.log` of the live release) and follow new lines as they are written. The plugin only reads them.
- Keep queue workers running per site, as the user, under systemd or Supervisor (the admin's choice). Their state and log are on the site page. See [Queue workers](docs/queue-workers.md).
- Run Artisan commands in the live release without SSH, such as `migrate:status`, `optimize:clear` or `queue:restart`, and follow their output live. See [Artisan commands](docs/artisan.md).
- Send deployment results to Slack, with one webhook for all sites or one per site. See [Slack notifications](docs/slack.md).
- Admins get an overview of every site plus global settings and per-user access.
- A Vue interface that keeps you informed: deployments are followed live from *queued* to *live* with a running log, every action shows what it is doing and how it went, and destructive actions ask first.

More detail:

| Document | Contents |
|---|---|
| [docs/deploy-scripts.md](docs/deploy-scripts.md) | the deploy pipeline, the default script, its variables and Forge aliases, Node.js |
| [docs/document-root.md](docs/document-root.md) | pointing a domain or subdomain at `current/public` |
| [docs/artisan.md](docs/artisan.md) | running Artisan commands from the plugin |
| [docs/queue-workers.md](docs/queue-workers.md) | queue workers under systemd or Supervisor |
| [docs/slack.md](docs/slack.md) | deployment results in Slack |
| [docs/admin-settings.md](docs/admin-settings.md) | admin settings, access, who owns `data/`, where files are stored |
| [docs/how-it-works.md](docs/how-it-works.md) | cron, dispatcher, worker and runner; the JSON API; the layout of a site |

## Security

The plugin is built so that root never runs user code: everything a deployment or Artisan command does runs as the DirectAdmin user, and root only starts `runuser`, reads its summary, reloads PHP-FPM and writes the systemd units or Supervisor programs that run queue workers as the user. A deploy script can still run any command as its user, which is why only users with SSH access may use the plugin by default. On CloudLinux/CageFS, `runuser` from root does not enter the user's cage. See [How it works](docs/how-it-works.md).

Please report vulnerabilities privately, as described in [SECURITY.md](SECURITY.md).

## Contributing

Development setup, tests, the local development server and the release process are described in [CONTRIBUTING.md](CONTRIBUTING.md).
