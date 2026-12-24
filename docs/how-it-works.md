# How it works

[← README](../README.md)

## Processes

```
/etc/cron.d/laravel_github_deploy (root, every minute)
 └─ bin/dispatcher.php            lists DirectAdmin users that may use the plugin and have sites
     └─ bin/worker.php <user>     one per user (bounded), as root:
         ├─ runuser -u <user> -- bin/runner.php      ← all git, file and script work runs as the user
         ├─ reads the runner's JSON summary from stdout
         ├─ systemctl reload php-fpmXY            (optional, for activated sites)
         └─ data/status/<user>.json               (admin overview)
     └─ QueueWorkers                  queue workers, when the admin turned them on:
         ├─ runuser -u <user> -- bin/runner.php --workers   ← the sites' worker settings, as the user
         ├─ systemd units or Supervisor programs, checked value by value (lgd-*)
         ├─ stops the workers of users who lost access, were suspended or removed a site
         └─ data/workers/<user>.json, data/status/_workers.json   (site page, admin overview)

bin/runner.php (as the user), per site:
  queued manual action? → run it
  poll interval passed? → ask GitHub (conditional request, ETag) → new target? → deploy
```

Root never runs user code and never reads files the user controls. It only checks whether `~/.laravel-github-deploy/sites.json` exists (and, for queue workers, when it changed), starts `runuser`, parses the runner's stdout, reloads PHP-FPM versions taken from an allow-list, and writes systemd units or Supervisor programs whose workers run as the user. See [Queue workers](queue-workers.md).

The runner also sends [Slack notifications](slack.md), as the user, once a result has been recorded.

[Artisan commands](artisan.md) do not go through cron: the user API starts them directly, as the user.

## Interface and API

The interface is a Vue 3 app (`ui/`, built into `plugin/images/app.js` and `app.css`). Every page (`user/*.html`, `admin/index.html`) returns the same small shell with boot data; the app then talks to a JSON API at `user/api.raw` and `admin/api.raw`, which DirectAdmin runs as the logged-in user and the logged-in admin's own account (for example `admin`) respectively:

```
GET  api.raw?action=overview|site|site_form|refs|env|log|app_log|commands|command_log|settings|csrf
POST api.raw?action=save_site|check_repo|deploy|deploy_ref|rollback|cancel_queue|run_command|stop_command|save_slack|test_slack|…   body: csrf=…&payload=<base64url JSON>
```

Writes carry the CSRF token and their data as one base64url-encoded JSON field, so deploy scripts and `.env` files arrive byte-for-byte whatever DirectAdmin does to POST data. Errors come back as `{"ok":false,"error":{"code","message","fields"}}` with a matching HTTP status (`422` validation, `409` busy, `403` csrf, …).

## Layout of a site

```
<base>/                        default ~/domains/<domain>, or ~/domains/<parent>/apps/<sub> for subdomains
├── releases/2611241430/       one directory per deploy, named yymmddHHMM (git checkout of the commit)
├── shared/.env                shared paths, symlinked into every release
├── shared/storage/
└── current -> releases/2611241430
```

The domain's document root must point to `current/<web dir>`; see [Changing the document root](document-root.md).

### Application directory

When the Laravel application is in a folder of the repository (a monorepo, for example `website/`), set the site's **application directory** to that folder. Only its contents become the release: `releases/<id>/artisan`, not `releases/<id>/website/artisan`. The web directory, the shared paths and the deploy script are then relative to it, so the defaults (`public`, `.env`, `storage`, `cd $DEPLOY_RELEASE_DIRECTORY`) work unchanged. Files outside the folder are not available during the build: a Composer `path` repository such as `../packages/*`, or a symlink that points out of the folder, will not resolve.

### Shared directory

The shared paths live in the site's **shared directory**, `shared/` by default. A site can use another folder name, or none: with an empty shared directory they sit directly in the base path (`<base>/.env`, `<base>/storage/`), and releases link to `../../.env`. The names `releases`, `current`, `public_html` and `private_html` are reserved. The shared directory can be changed until the site has a live release. After that, the release links depend on it, and the plugin never moves files.
