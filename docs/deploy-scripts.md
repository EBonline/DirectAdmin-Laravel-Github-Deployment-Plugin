# Deploy scripts

[← README](../README.md)

## Deploy pipeline

1. Take a per-site lock. A site is never deployed twice at once.
2. Find the target:
   - **Testing:** the head commit of the branch.
   - **Staging:** the newest published pre-release from `GET /releases`. When the site has a branch, the newest pre-release whose tag is on it: `GET /compare/<branch>...<tag>` must say the tag is behind the branch or identical to it. At most the 10 newest pre-releases are checked, and only when the release list changed. GitHub's `target_commitish` is not used: it names the default branch when a release is created from a tag that was already pushed.
   - **Production:** `GET /releases/latest`, which skips drafts and pre-releases.
3. Fetch into a bare cache at `~/.laravel-github-deploy/repos/<site>.git` and resolve the commit (for staging and production, the tag's commit).
4. Run the deploy script with bash as the user. It has a clean environment and the admin's timeout. The log first lists the toolchain the script will find on `PATH`, for example `Toolchain: PHP 8.3.14, Composer 2.8.4, Node.js 22.11.0, npm 10.9.0`. A missing tool shows as `Node.js not found`, followed by the `PATH` that was searched. A Node.js older than 22 is marked *too old*.
   - **`$CREATE_RELEASE()`** clones from the cache into `releases/<id>`, checks out the commit, updates submodules, writes `REVISION` (the commit hash) and, when deploying a release or pre-release, `VERSION` (its tag, for example `v1.2.0`), and links the shared paths. With an [application directory](how-it-works.md#application-directory), the commit is checked out into `releases/.<id>.checkout` first, only that folder is moved to `releases/<id>`, and the rest of the checkout is removed; the release then has no `.git`. On the first deploy, the shared directory is seeded from the repository: `storage/` is moved there, and `.env` is created from `.env.example`.
   - **`$ACTIVATE_RELEASE()`** switches `current` atomically (`rename` of a new symlink) and removes old releases beyond the keep count. It never removes the live release or the one it replaced.
   - **`$RESTART_QUEUES()`** runs `php artisan queue:restart` in the live release.
   - **`$REQUIRE_NODE()`** stops the deployment unless Node.js 22 or newer and `npm` are on the script's `PATH`, and logs their versions. It sees `PATH` as the script has set it so far, so a `PATH` change above it counts. When they are missing, the error names the `PATH` that was searched. When Node.js is too old, it names the version and path found. If nvm, Volta or fnm is installed in the home directory, the error also says what to do. For example, it gives `nvm install 22` to run once over SSH when nvm has no new enough version.
5. **Failure before activation:** the release directory is removed and `current` is never touched. **Failure after activation:** the release stays live and the deploy is marked *failed after activation*.
6. A target that failed is **not retried automatically**. Push a fix, publish a new release, or press *Deploy now*.

## Default deploy script (Laravel)

```bash
$CREATE_RELEASE()

cd $DEPLOY_RELEASE_DIRECTORY

$DEPLOY_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

if [ -f package.json ]; then
    $REQUIRE_NODE()
    npm ci
    npm run build
fi

$DEPLOY_PHP artisan storage:link
$DEPLOY_PHP artisan migrate --force
$DEPLOY_PHP artisan optimize

$ACTIVATE_RELEASE()

$RESTART_QUEUES()
```

## Variables available to the script

| Variable(s) | Meaning |
|---|---|
| `DEPLOY_RELEASE_DIRECTORY` | the new release |
| `DEPLOY_SITE_PATH` | the `current` symlink |
| `DEPLOY_SITE_ROOT` | the base path |
| `DEPLOY_SHARED_DIRECTORY` | the site's shared directory (`<base>/shared` by default; the base path itself when the site has none) |
| `DEPLOY_ID` | the deploy id |
| `DEPLOY_ENVIRONMENT` | `testing`, `staging` or `production` |
| `DEPLOY_BRANCH`, `DEPLOY_TAG`, `DEPLOY_COMMIT` | what is being deployed |
| `DEPLOY_COMMIT_MESSAGE`, `DEPLOY_AUTHOR` | commit details |
| `DEPLOY_MANUAL` | `1` when started by hand |
| `DEPLOY_PHP` | the selected CustomBuild PHP binary; its directory is also first on `PATH` |
| `DEPLOY_COMPOSER` | runs Composer with that PHP |

Forge aliases are also exported, so Forge scripts work unchanged: `FORGE_RELEASE_DIRECTORY`, `FORGE_SITE_PATH`, `FORGE_SITE_ROOT`, `FORGE_SITE_BRANCH`, `FORGE_PHP`, `FORGE_COMPOSER`, `FORGE_DEPLOY_COMMIT`, `FORGE_DEPLOY_MESSAGE`, `FORGE_DEPLOY_AUTHOR`, `FORGE_MANUAL_DEPLOY`, `FORGE_SITE_USER`.

## Node.js

When a release contains a `package.json`, the default script runs `$REQUIRE_NODE()` before `npm ci` and `npm run build`. If `node` or `npm` is not on `PATH`, or Node.js is older than 22, the deployment stops with a clear error and the live release keeps running. Earlier versions skipped the build without a warning in that case. Deploy scripts start with this `PATH`, in order:

1. the selected PHP's directory;
2. the admin's Node.js binary, if set (see [Admin settings](admin-settings.md));
3. `~/.local/bin` and `~/bin`;
4. the Node.js installed with nvm, if any;
5. `/usr/local/bin:/usr/bin:/bin`.

Node.js can be installed system-wide (the *Diagnostics* card shows whether it is on `/usr/local/bin:/usr/bin:/bin`), set by the admin, or installed per user with nvm, which deploy scripts find by themselves. The admin account cannot look in users' home directories, so each user's cron run reports the nvm Node.js its deploy scripts use, and the *Diagnostics* card lists it per user.

**nvm needs no changes to the deploy script.** Deploy scripts get `~/.nvm/versions/node/<version>/bin` (or `~/.config/nvm/…`) on `PATH`, whatever versions are installed:

- nvm's default version (`nvm alias default`, following aliases such as `lts/*`), when it is 22 or newer;
- otherwise the newest installed version that is;
- with no version 22 or newer installed, the newest one, so the error names it.

The site settings page warns when the script uses npm but npm, or Node.js 22 or newer, is not on that `PATH`. It also offers the new default script to sites that still use the previous one. If the app needs no frontend build, remove the `package.json` block from the script.
