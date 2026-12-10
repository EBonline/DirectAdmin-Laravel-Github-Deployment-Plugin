# Contributing

[← README](README.md) · How the plugin is put together: [docs/how-it-works.md](docs/how-it-works.md)

## Development

```bash
composer install
vendor/bin/phpunit                 # PHP unit tests
tests/integration/run.sh           # end-to-end: local bare repo + fake GitHub API (php -S)

cd ui && npm ci
npm run typecheck && npm test      # TypeScript check and Vitest unit tests
npm run build                      # → plugin/images/app.js, app.css
npm run dev                        # rebuild on every change

./build.sh                         # dist/laravel_github_deploy.tar.gz
```

**Trying the interface without DirectAdmin:** `KEEP=1 tests/integration/run.sh` leaves its fixture behind (*"Kept /tmp/…"*). `ui/dev/serve.sh /tmp/…` then serves the plugin at `http://127.0.0.1:8090/CMD_PLUGINS/plugin/` (DirectAdmin names the URLs after the plugin folder) with a fake GitHub, and runs the scheduler every 15 seconds so deployments really happen. `NO_CRON=1` stops the scheduler (to see a stuck queue), `GD_DEV_LATENCY_MS=800` slows every request, and `touch /tmp/…/logged-out` simulates an expired DirectAdmin session. Like Evolution, the page shows the plugin in a frame, and its *Evolution mode* switch (Light/Dark/Auto) sets the `mode:light`/`mode:dark` class the plugin follows.

Frontend layout: `ui/src/api/` (client and types), `composables/` (polling, toasts, confirmations, connection and session handling, deploy notifications), `components/`, `user/pages/` (one per URL: `index.html`, `site.html`, `edit.html`, `env.html`, `log.html`, `applog.html`, `artisan.html`, `ref.html`, `settings.html`) and `admin/`.

## Tests

The integration test runs the real runner, helper, dispatcher, worker and UI scripts in a temporary directory. It sets `GIT_DEPLOY_TEST_MODE=1`, which enables `GIT_DEPLOY_*` path and URL overrides that are ignored in production. It covers:

- first deploy, shared-path seeding, no-op polls (304) and new commits;
- failing builds without retry loops, cleanup, production releases and staging pre-releases (with and without a branch);
- rollback without redeploy, deploying a chosen commit, and auto-deploy off;
- concurrent runs, recovery of interrupted deploys, and the dispatcher chain;
- Artisan commands: running, failing, refused and destructive commands, stopping, and interrupted commands;
- the JSON API: CSRF, entity-encoded and missing POST data, byte-exact scripts and `.env` files, field errors, busy conflicts, the repository check, the document-root check, access overrides and the admin settings.

## Building the package

```bash
./build.sh                      # → dist/laravel_github_deploy.tar.gz
```

Building needs Node.js 22 or newer for the interface (`ui/`). The DirectAdmin server only needs Node.js for apps whose deploy script builds frontend assets. `SKIP_UI_BUILD=1 ./build.sh` packages interface files that are already built.

## Releasing

Releases are built by GitHub Actions (`.github/workflows/release.yml`) when a version tag is pushed. Bump the version and get it onto `main` (directly or through a pull request):

```bash
V=0.3.1
sed -i "s/^version=.*/version=$V/" plugin/plugin.conf
(cd ui && npm version "$V" --no-git-tag-version)       # keeps ui/package.json in step
git commit -am "Release $V"
```

Then tag the commit on `main` and push only the tag:

```bash
git checkout main && git pull
git tag "v$V"
git push origin "v$V"
```

**Do not create or publish the release in the GitHub interface.** This repository has immutable releases: once a release is published, no files can be attached to it, and its tag can never be reused, not even after the release is deleted. A release published by hand therefore stays without the package. The workflow creates the release itself, as a draft that it publishes once the package is attached. You can edit the title and notes afterwards.

The workflow:

1. checks that the tag is `v` + `version=` from `plugin/plugin.conf`, and that a stable version is tagged on `main`;
2. runs the PHP unit and integration tests and the interface checks and tests, then builds the package with `build.sh`;
3. creates the GitHub release with `laravel_github_deploy.tar.gz` and its `.sha256` attached and generated notes. A draft release that already exists for the tag gets the files and stays a draft for you to publish. A release that was already published only gets a warning;
4. for stable versions, replaces the `dist` branch with the package and a `version.txt`. Servers check that branch, so this is the step that offers the update to them. It never publishes a version older than the one already on `dist`.

If a run fails after the release was published, fix the cause and release the next patch version: the tag cannot be used again.

A version with a `-`, such as `0.3.0-rc.1` (tag `v0.3.0-rc.1`), becomes a GitHub pre-release only. It can be tagged on any branch and is not offered to servers; to try it, upload its package by hand.

The `dist` branch is managed by the workflow and holds a single commit. Do not commit to it.
