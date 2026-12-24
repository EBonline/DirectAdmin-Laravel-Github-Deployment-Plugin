#!/usr/bin/env bash
# End-to-end test of the deploy loop against a local bare repository and a fake
# GitHub API. Runs entirely in a temporary directory; needs php, git and curl.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
PLUGIN=$ROOT/plugin
HERE=$ROOT/tests/integration
PHP=${PHP:-$(command -v php)}
T=$(mktemp -d)
T=$(cd "$T" && pwd -P)
SERVER_PID=

cleanup() {
    [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true
    if [ "${KEEP:-0}" = 1 ]; then echo "Kept $T"; else rm -rf "$T"; fi
}
trap cleanup EXIT

PASS=0
pass() { PASS=$((PASS + 1)); printf '  \033[32m✓\033[0m %s\n' "$1"; }
fail() { printf '  \033[31m✗ %s\033[0m\n' "$1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/      /'; exit 1; }
assert_eq() { [ "$1" = "$2" ] && pass "$3" || fail "$3" "expected: $2"$'\n'"actual:   $1"; }
assert_contains() { case "$1" in *"$2"*) pass "$3" ;; *) fail "$3" "missing: $2"$'\n'"in: $(printf '%s' "$1" | tail -c 1500)" ;; esac; }
assert_not_contains() { case "$1" in *"$2"*) fail "$3" "unexpected: $2" ;; *) pass "$3" ;; esac; }
section() { printf '\n\033[1m%s\033[0m\n' "$1"; }
json() { "$PHP" "$HERE/json.php" "$@"; }

# ---------------------------------------------------------------- fixtures
HOME_DIR=$T/home
DATA=$HOME_DIR/.laravel-github-deploy
mkdir -p "$HOME_DIR/domains/example.test/public_html" "$T/remotes/acme" "$T/fake" "$T/plugin-data" "$T/bin"
echo "DirectAdmin default page" > "$HOME_DIR/domains/example.test/public_html/index.html"
echo '[]' > "$T/fake/releases.json"

cat > "$T/bin/composer" <<'PHPEOF'
<?php echo "composer " . implode(' ', array_slice($argv, 1)) . "\n";
PHPEOF

git init --quiet --bare "$T/remotes/acme/app.git"
git -C "$T/remotes/acme/app.git" symbolic-ref HEAD refs/heads/main
WORK=$T/work
git init --quiet -b main "$WORK"
git -C "$WORK" config user.email dev@example.test
git -C "$WORK" config user.name "Dev Eloper"
git -C "$WORK" remote add origin "$T/remotes/acme/app.git"
mkdir -p "$WORK/public" "$WORK/storage/app/public" "$WORK/storage/logs"
touch "$WORK/storage/app/public/.gitignore" "$WORK/storage/logs/.gitignore"
echo "APP_NAME=Example" > "$WORK/.env.example"
cat > "$WORK/artisan" <<'PHPEOF'
<?php
$a = array_slice($argv, 1);
if (($a[0] ?? '') === 'args') { echo json_encode($a), "\n"; exit; }
if (($a[0] ?? '') === 'fail') { echo "failing\n"; exit(3); }
if (($a[0] ?? '') === 'slow') { echo "slow start\n"; sleep(30); }
echo "artisan " . implode(' ', $a) . " in " . getcwd() . "\n";
PHPEOF

commit() { # message, version
    echo "<?php echo 'version $2';" > "$WORK/public/index.php"
    git -C "$WORK" add -A
    git -C "$WORK" commit --quiet -m "$1"
    git -C "$WORK" push --quiet origin main 2>/dev/null
    git -C "$WORK" rev-parse HEAD
}
SHA1=$(commit "Initial version" 1)

PORT=$(( 20000 + RANDOM % 20000 ))
GD_FAKE_DIR=$T/fake GD_FAKE_REMOTES=$T/remotes "$PHP" -S "127.0.0.1:$PORT" "$HERE/fake-github.php" >"$T/fake/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.1; done

export GIT_DEPLOY_TEST_MODE=1
export GIT_DEPLOY_HOME=$HOME_DIR
export GIT_DEPLOY_PLUGIN_DATA=$T/plugin-data
export GIT_DEPLOY_API_BASE=http://127.0.0.1:$PORT
export GIT_DEPLOY_SLACK_BASE=http://127.0.0.1:$PORT/slack
export GIT_DEPLOY_CLONE_BASE=file://$T/remotes
export GIT_DEPLOY_PHP_BIN=$PHP
export GIT_DEPLOY_COMPOSER=$T/bin/composer
export GIT_DEPLOY_PHP_DIR_GLOB=$T/no-php-dirs
ME=$(id -un)
unset USERNAME || true

runner() { "$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/runner.php" --force-poll "$@"; }
ui() { # page [query]: the HTML shell of a user page
    QUERY_STRING=${2:-} POST= USERNAME=$ME "$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/app/user.php" "$1"
}
b64url() { printf '%s' "$1" | base64 -w0 | tr '+/' '-_' | tr -d '='; }
apiraw() { # app query post: raw response of api.raw (status line, headers, JSON)
    QUERY_STRING=$2 POST=$3 REQUEST_METHOD=$([ -n "$3" ] && echo POST || echo GET) USERNAME=$ME \
        "$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/app/$1.php" api
}
api() { # action [query] [payload-json] [csrf]: GET without a payload, POST with one
    if [ -n "${3:-}" ]; then
        apiraw user "action=$1${2:+&$2}" "csrf=${4:-$CSRF}&payload=$(b64url "$3")"
    else
        apiraw user "action=$1${2:+&$2}" ""
    fi
}
adminapi() { # action [payload-json]
    if [ -n "${2:-}" ]; then
        apiraw admin "action=$1" "csrf=$ACSRF&payload=$(b64url "$2")"
    else
        apiraw admin "action=$1" ""
    fi
}
jget() { # response dot.path: a value from the JSON body of an api response
    printf '%s' "$1" | sed '1,/^$/d' > "$T/resp.json"
    json "$T/resp.json" "$2"
}

TEST_SCRIPT='$CREATE_RELEASE()

cd $DEPLOY_RELEASE_DIRECTORY
echo "building $DEPLOY_COMMIT on [$DEPLOY_BRANCH] tag [$DEPLOY_TAG] env $DEPLOY_ENVIRONMENT manual=$DEPLOY_MANUAL"
echo "forge release dir $FORGE_RELEASE_DIRECTORY"
test -f public/index.php
if [ -f FAIL_BUILD ]; then echo "failing on purpose"; exit 3; fi
if [ -f SLOW_BUILD ]; then sleep 3; fi
$DEPLOY_COMPOSER install --no-dev
$DEPLOY_PHP artisan migrate --force
if env | grep -q "^GIT_CONFIG_VALUE_0="; then echo "TOKEN LEAKED"; fi
if [ -f package.json ]; then
    if [ -f NO_NODE ]; then PATH=/nonexistent; elif [ -f OLD_NODE ]; then PATH="$HOME/old-node/bin:$PATH"; elif [ ! -f KEEP_PATH ]; then PATH="$HOME/node/bin:$PATH"; fi
    $REQUIRE_NODE()
    npm ci
    npm run build
fi

$ACTIVATE_RELEASE()

$RESTART_QUEUES()'

mkdir -p "$DATA"
chmod 700 "$DATA"
S="$TEST_SCRIPT" H="$HOME_DIR" D="$DATA" "$PHP" -r '
$script = getenv("S"); $h = getenv("H");
$common = ["auto_deploy" => true, "php" => "default", "web_dir" => "public", "shared_paths" => [".env", "storage"], "script" => $script, "created_at" => time(), "repo" => "acme/app"];
$sites = ["sites" => [
  "test-example-test" => ["id" => "test-example-test", "hostname" => "test.example.test", "base_path" => "$h/domains/example.test/apps/test", "environment" => "testing", "branch" => "main", "keep_releases" => 3] + $common,
  "example-test" => ["id" => "example-test", "hostname" => "example.test", "base_path" => "$h/domains/example.test", "environment" => "production", "branch" => "main", "keep_releases" => 5, "shared_dir" => ""] + $common,
]];
file_put_contents(getenv("D") . "/sites.json", json_encode($sites, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
file_put_contents(getenv("D") . "/credentials.json", json_encode(["default" => "test_token_0123456789abcdef", "sites" => []]));
'

TB=$HOME_DIR/domains/example.test/apps/test
PB=$HOME_DIR/domains/example.test
TSTATE=$DATA/state/test-example-test.json
PSTATE=$DATA/state/example-test.json
releases() { ls "$1/releases" 2>/dev/null | wc -l | tr -d ' '; }
live() { cat "$1/current/public/index.php" 2>/dev/null || echo none; }
lastlog() { cat "$DATA/logs/$1/$(json "$2" history.0.id).log"; }

# ------------------------------------------------------------------ tests
section "First poll: testing site deploys the branch head, production waits for a release"
OUT=$(runner)
assert_contains "$OUT" '"activated":[{"site":"test-example-test","php":"default"}]' "runner reports the activation as JSON"
assert_eq "$(json "$TSTATE" history.0.status)" success "deployment succeeded"
assert_eq "$(live "$TB")" "<?php echo 'version 1';" "current serves version 1"
assert_eq "$(readlink "$TB/current")" "releases/$(json "$TSTATE" history.0.release)" "current is a relative symlink into releases/"
assert_eq "$(readlink "$TB/current/.env")" "../../shared/.env" ".env is linked to shared/"
assert_eq "$(cat "$TB/shared/.env")" "APP_NAME=Example" "shared/.env was created from .env.example"
assert_eq "$(readlink "$TB/current/storage")" "../../shared/storage" "storage is linked to shared/"
[ -f "$TB/shared/storage/logs/.gitignore" ] && pass "shared/storage was seeded from the repository" || fail "storage seed"
assert_eq "$(cat "$TB/current/REVISION")" "$SHA1" "REVISION contains the commit"
[ ! -e "$TB/current/VERSION" ] && pass "a branch deploy has no VERSION" || fail "a branch deploy wrote VERSION"
assert_eq "$(git -C "$TB/current" remote get-url origin)" "https://github.com/acme/app.git" "origin URL has no credentials"
LOG=$(lastlog test-example-test "$TSTATE")
assert_contains "$LOG" "building $SHA1 on [main] tag [] env testing manual=0" "deploy script received the DEPLOY_* variables"
assert_contains "$LOG" "forge release dir $TB/releases/" "Forge aliases are exported"
assert_contains "$LOG" "composer install --no-dev" "DEPLOY_COMPOSER works"
assert_contains "$LOG" "artisan queue:restart in $TB/releases/$(json "$TSTATE" history.0.release)" "\$RESTART_QUEUES() runs in the live release"
assert_not_contains "$LOG" "TOKEN LEAKED" "GitHub token is not exported to the deploy script"
assert_contains "$LOG" "Toolchain: PHP " "the deploy log lists PHP, Composer, Node.js and npm"
assert_eq "$(cat "$PB/public_html/index.html")" "DirectAdmin default page" "public_html is untouched"
assert_eq "$(releases "$PB")" 0 "production site has no release yet"
assert_eq "$(json "$PSTATE" remote)" null "production knows there is no release"
assert_eq "$(stat -c %a "$DATA")" 700 "~/.laravel-github-deploy is private"

section "No change on GitHub: nothing is deployed and the ETag is reused"
runner >/dev/null
assert_eq "$(json "$TSTATE" history | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN), true));')" 1 "no second deployment"
assert_contains "$(tail -n 2 "$T/fake/requests.log")" "304 /repos/acme/app/commits" "conditional request answered with 304"

section "New commit: deployed automatically"
SHA2=$(commit "Second version" 2)
runner >/dev/null
assert_eq "$(live "$TB")" "<?php echo 'version 2';" "current serves version 2"
assert_eq "$(releases "$TB")" 2 "two releases on disk"
assert_eq "$(json "$TSTATE" history.0.message)" "Second version" "commit message recorded"

section "Failing build: release discarded, site keeps running, no retry loop"
touch "$WORK/FAIL_BUILD"
SHA3=$(commit "Broken build" 3)
runner >/dev/null
assert_eq "$(json "$TSTATE" history.0.status)" failed "deployment marked failed"
assert_contains "$(json "$TSTATE" history.0.error)" "exit code 3" "exit code reported"
assert_eq "$(live "$TB")" "<?php echo 'version 2';" "version 2 is still live"
assert_eq "$(releases "$TB")" 2 "failed release was removed"
assert_contains "$(lastlog test-example-test "$TSTATE")" "Removed unfinished release" "log explains the cleanup"
runner >/dev/null
assert_eq "$(json "$TSTATE" history.0.target_id)" "$SHA3" "failed commit is not retried automatically"
assert_eq "$(json "$TSTATE" history | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN), true));')" 3 "still three history entries"

section "Fix pushed: deploys again; old releases are cleaned up (keep 3)"
rm "$WORK/FAIL_BUILD"
commit "Fixed" 4 >/dev/null
runner >/dev/null
commit "Five" 5 >/dev/null
runner >/dev/null
SHA6=$(commit "Six" 6)
runner >/dev/null
assert_eq "$(live "$TB")" "<?php echo 'version 6';" "version 6 is live"
assert_eq "$(releases "$TB")" 3 "only 3 releases kept"

section "Production: deploys the latest published release only"
git -C "$WORK" tag v1.0.0 "$SHA2"
git -C "$WORK" tag v2.0.0-rc1 "$SHA6"
git -C "$WORK" push --quiet origin --tags 2>/dev/null
cat > "$T/fake/releases.json" <<JSON
[{"tag_name":"v1.0.0","name":"First release"},
 {"tag_name":"v2.0.0-rc1","prerelease":true},
 {"tag_name":"v3.0.0","draft":true}]
JSON
runner >/dev/null
assert_eq "$(json "$PSTATE" history.0.status)" success "release deployed"
assert_eq "$(json "$PSTATE" history.0.label)" v1.0.0 "v1.0.0 deployed (pre-release and draft ignored)"
assert_eq "$(live "$PB")" "<?php echo 'version 2';" "production serves the tagged commit"
assert_contains "$(lastlog example-test "$PSTATE")" "on [] tag [v1.0.0] env production" "DEPLOY_TAG is set"
assert_eq "$(cat "$PB/current/VERSION")" v1.0.0 "VERSION contains the release tag"
assert_eq "$(readlink "$PB/current/.env")" "../../.env" "without a shared directory, .env is linked to the base path"
assert_eq "$(cat "$PB/.env")" "APP_NAME=Example" ".env in the base path was created from .env.example"
assert_eq "$(readlink "$PB/current/storage")" "../../storage" "storage is linked to the base path"
[ -f "$PB/storage/logs/.gitignore" ] && pass "storage in the base path was seeded from the repository" || fail "storage seed in the base path"
[ ! -e "$PB/shared" ] && pass "no shared/ directory is created" || fail "shared/ exists without a shared directory"
assert_eq "$(cat "$PB/public_html/index.html")" "DirectAdmin default page" "public_html is still untouched"
assert_eq "$(releases "$TB")" 3 "testing site in apps/test is unaffected"

section "Rollback: previous release goes live and is not redeployed"
PREV=$(ls "$TB/releases" | sort | tail -n 2 | head -n 1)
echo "{\"action\":\"rollback\",\"release\":\"$PREV\"}" > "$DATA/queue/test-example-test.json"
runner >/dev/null
assert_eq "$(readlink "$TB/current")" "releases/$PREV" "current points to the previous release"
assert_eq "$(json "$TSTATE" history.0.type)" rollback "rollback recorded"
runner >/dev/null
assert_eq "$(json "$TSTATE" history.0.type)" rollback "next poll does not redeploy the branch head"

section "Deploy a chosen commit"
echo "{\"action\":\"deploy_ref\",\"ref\":\"${SHA1:0:10}\"}" > "$DATA/queue/test-example-test.json"
runner >/dev/null
assert_eq "$(live "$TB")" "<?php echo 'version 1';" "older commit deployed on request"
assert_contains "$(lastlog test-example-test "$TSTATE")" "manual=1" "DEPLOY_MANUAL=1"
[ ! -f "$DATA/queue/test-example-test.json" ] && pass "queue file consumed" || fail "queue file left behind"

section "Manual deploy and auto-deploy off"
json "$DATA/sites.json" sites.example-test.auto_deploy --set false
echo '[{"tag_name":"v1.0.0"},{"tag_name":"v1.1.0","name":"Minor"}]' > "$T/fake/releases.json"
git -C "$WORK" tag v1.1.0 "$SHA6" && git -C "$WORK" push --quiet origin --tags 2>/dev/null
runner >/dev/null
assert_eq "$(json "$PSTATE" history.0.label)" v1.0.0 "auto-deploy off: new release not deployed"
assert_eq "$(json "$PSTATE" remote.label)" v1.1.0 "but it is shown as available"
echo '{"action":"deploy"}' > "$DATA/queue/example-test.json"
runner >/dev/null
assert_eq "$(json "$PSTATE" history.0.label)" v1.1.0 "Deploy now deploys the latest release"
assert_eq "$(live "$PB")" "<?php echo 'version 6';" "production serves v1.1.0"

section "Staging: deploys the newest pre-release, optionally only one on its branch"
SB=$HOME_DIR/domains/example.test/apps/staging
SSTATE=$DATA/state/staging-example-test.json
"$PHP" -r '
$d = json_decode(file_get_contents($argv[1]), true);
$d["sites"]["staging-example-test"] = array_replace($d["sites"]["example-test"], ["id" => "staging-example-test", "hostname" => "staging.example.test", "base_path" => $argv[2], "environment" => "staging", "branch" => "dev", "auto_deploy" => true, "keep_releases" => 3]);
file_put_contents($argv[1], json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' "$DATA/sites.json" "$SB"
# dev branches off v1.0.0, so v2.0.0-rc1 (tagged on main's head earlier) is not on dev.
git -C "$WORK" checkout --quiet -b dev "$SHA2"
echo "<?php echo 'version dev';" > "$WORK/public/index.php"
git -C "$WORK" commit --quiet -am "Dev work"
git -C "$WORK" tag v1.2.0-rc1
git -C "$WORK" push --quiet origin dev v1.2.0-rc1 2>/dev/null
git -C "$WORK" checkout --quiet main
cat > "$T/fake/releases.json" <<JSON
[{"tag_name":"v1.0.0"},
 {"tag_name":"v1.1.0","name":"Minor"},
 {"tag_name":"v1.2.0-rc1","prerelease":true},
 {"tag_name":"v2.0.0-rc1","prerelease":true}]
JSON
runner --site=staging-example-test >/dev/null
assert_eq "$(json "$SSTATE" history.0.status)" success "pre-release deployed"
assert_eq "$(json "$SSTATE" history.0.label)" v1.2.0-rc1 "the newest pre-release on dev (a newer one on main and full releases are ignored)"
assert_eq "$(live "$SB")" "<?php echo 'version dev';" "staging serves the pre-release's commit"
assert_contains "$(lastlog staging-example-test "$SSTATE")" "on [] tag [v1.2.0-rc1] env staging" "DEPLOY_TAG and DEPLOY_ENVIRONMENT=staging are set"
assert_eq "$(cat "$SB/current/VERSION")" v1.2.0-rc1 "VERSION contains the pre-release tag"
assert_contains "$(cat "$T/fake/requests.log")" "/compare/dev...v2.0.0-rc1" "the branch is checked with the compare API"
: > "$T/fake/requests.log"
runner --site=staging-example-test >/dev/null
assert_eq "$(json "$SSTATE" history | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN), true));')" 1 "no change: nothing is deployed"
assert_contains "$(cat "$T/fake/requests.log")" "304 /repos/acme/app/releases" "conditional request answered with 304"
assert_not_contains "$(cat "$T/fake/requests.log")" "/compare/" "no branch checks when nothing changed"
OUT=$(api refs "site=staging-example-test")
assert_eq "$(jget "$OUT" kind)" prerelease "the refs page knows it lists pre-releases"
assert_eq "$(jget "$OUT" items | "$PHP" -r 'echo implode(",", array_column(json_decode(stream_get_contents(STDIN), true), "id"));')" "v2.0.0-rc1,v1.2.0-rc1" "it lists only pre-releases"
json "$DATA/sites.json" sites.staging-example-test.branch --set '"nope"'
runner --site=staging-example-test >/dev/null
assert_contains "$(json "$SSTATE" poll_error)" "Branch nope was not found" "a missing branch is reported"
json "$DATA/sites.json" sites.staging-example-test.branch --set '""'
runner --site=staging-example-test >/dev/null
assert_eq "$(json "$SSTATE" history.0.label)" v2.0.0-rc1 "without a branch, the newest pre-release from any branch is deployed"
assert_eq "$(live "$SB")" "<?php echo 'version 6';" "staging serves v2.0.0-rc1"
echo '{"action":"deploy_ref","ref":"v1.0.0"}' > "$DATA/queue/staging-example-test.json"
runner --site=staging-example-test >/dev/null
assert_eq "$(json "$SSTATE" history.0.label)" v1.0.0 "any tag can be deployed by hand"
assert_eq "$(live "$PB")" "<?php echo 'version 6';" "production still serves v1.1.0"
"$PHP" -r '
$d = json_decode(file_get_contents($argv[1]), true);
unset($d["sites"]["staging-example-test"]);
file_put_contents($argv[1], json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' "$DATA/sites.json"

section "Concurrent runs never deploy the same site twice"
touch "$WORK/SLOW_BUILD"
commit "Slow" 7 >/dev/null
BEFORE=$(releases "$TB")
runner --site=test-example-test >/dev/null &
FIRST=$!
sleep 1
runner --site=test-example-test >/dev/null
wait "$FIRST"
assert_eq "$(releases "$TB")" "$BEFORE" "keep-count unchanged (3)"
assert_eq "$(json "$TSTATE" history | "$PHP" -r '$h=json_decode(stream_get_contents(STDIN),true); echo count(array_filter($h, fn($e)=>($e["commit_message"]??"")==="Slow"));')" 1 "exactly one deployment of the new commit"
rm "$WORK/SLOW_BUILD"

section "Interrupted deployment is recovered"
mkdir -p "$TB/releases/20200101000000/public"
json "$TSTATE" running --set '{"id":"20200101000000","started_at":1}'
HIST=$(json "$TSTATE" history)
json "$TSTATE" history --set "[{\"id\":\"20200101000000\",\"type\":\"deploy\",\"release\":\"20200101000000\",\"status\":\"running\",\"label\":\"x\",\"started_at\":1},${HIST:1}"
runner >/dev/null
assert_eq "$(json "$TSTATE" running)" null "running flag cleared"
assert_eq "$(json "$TSTATE" history | "$PHP" -r '$h=json_decode(stream_get_contents(STDIN),true); foreach($h as $e) if($e["id"]==="20200101000000") echo $e["status"];')" failed "interrupted entry marked failed"
[ ! -d "$TB/releases/20200101000000" ] && pass "unfinished release removed" || fail "unfinished release still on disk"

section "Root dispatcher → worker → runner chain (test mode, no runuser)"
mkdir -p "$T/da-users/$ME"
echo "suspended=no" > "$T/da-users/$ME/user.conf"
export GIT_DEPLOY_DA_USERS_DIR=$T/da-users
commit "Eight" 8 >/dev/null
"$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/dispatcher.php" --foreground
assert_eq "$(live "$TB")" "<?php echo 'version 7';" "not deployed before the poll interval has passed"
json "$TSTATE" last_poll --set "$(( $(date +%s) - 300 ))"
"$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/dispatcher.php" --foreground
STATUS=$T/plugin-data/status/$ME.json
assert_eq "$(json "$STATUS" sites.0.hostname)" example.test "status file lists the sites for the admin overview"
assert_contains "$(json "$STATUS" fpm)" "php-fpm" "PHP-FPM reload requested after activation"
assert_eq "$(live "$TB")" "<?php echo 'version 8';" "commit deployed through the dispatcher"
assert_eq "$(json "$T/plugin-data/status/_dispatcher.json" eligible_users)" 1 "dispatcher found the user"
echo "suspended=yes" > "$T/da-users/$ME/user.conf"
"$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/dispatcher.php" --foreground
assert_eq "$(json "$T/plugin-data/status/_dispatcher.json" eligible_users)" 0 "suspended users are skipped"

section "Frontend build: Node.js and npm are required when the release has a package.json"
mkdir -p "$HOME_DIR/node/bin" "$HOME_DIR/old-node/bin" "$HOME_DIR/.nvm"
printf '#!/bin/sh\necho v22.11.0\n' > "$HOME_DIR/node/bin/node"
printf '#!/bin/sh\necho v20.11.1\n' > "$HOME_DIR/old-node/bin/node"
printf '#!/bin/sh\nif [ "$1" = --version ]; then echo 10.9.0; else echo "fake npm $*"; fi\n' > "$HOME_DIR/node/bin/npm"
cp "$HOME_DIR/node/bin/npm" "$HOME_DIR/old-node/bin/npm"
chmod 755 "$HOME_DIR"/node/bin/* "$HOME_DIR"/old-node/bin/*
touch "$HOME_DIR/.nvm/nvm.sh"
echo '{"private":true}' > "$WORK/package.json"
touch "$WORK/NO_NODE"
BEFORE=$(releases "$TB")
commit "Needs Node.js" 9 >/dev/null
runner --site=test-example-test >/dev/null
assert_eq "$(json "$TSTATE" history.0.status)" failed "deployment stops when node and npm are missing"
assert_contains "$(json "$TSTATE" history.0.error)" "exit code 1: Node.js 22 or newer and npm are needed to build this release, but node and npm were not found on PATH (/nonexistent)" "the history says why"
LOG=$(lastlog test-example-test "$TSTATE")
assert_contains "$LOG" 'nvm is installed in ~/.nvm, but without any Node.js version. Run this once over SSH: nvm install 22' "the log points at the empty nvm installation"
assert_not_contains "$LOG" "fake npm" "npm is not run"
assert_eq "$(live "$TB")" "<?php echo 'version 8';" "the previous release stays live"
assert_eq "$(releases "$TB")" "$BEFORE" "the unfinished release was removed"
rm "$WORK/NO_NODE"
touch "$WORK/OLD_NODE"
commit "Node.js too old" 10 >/dev/null
runner --site=test-example-test >/dev/null
assert_eq "$(json "$TSTATE" history.0.status)" failed "deployment stops when Node.js is older than 22"
assert_contains "$(json "$TSTATE" history.0.error)" "Node.js 22 or newer is needed to build this release, but $HOME_DIR/old-node/bin/node is version 20.11.1" "the history names the old version"
assert_not_contains "$(lastlog test-example-test "$TSTATE")" "fake npm" "npm is not run with an old Node.js"
assert_eq "$(live "$TB")" "<?php echo 'version 8';" "the previous release is still live"
rm "$WORK/OLD_NODE"
commit "Node.js available" 11 >/dev/null
runner --site=test-example-test >/dev/null
assert_eq "$(json "$TSTATE" history.0.status)" success "deploys once Node.js 22 and npm are on PATH"
LOG=$(lastlog test-example-test "$TSTATE")
assert_contains "$LOG" "==> Node.js 22.11.0 ($HOME_DIR/node/bin/node), npm 10.9.0" "\$REQUIRE_NODE() logs the versions it found"
assert_contains "$LOG" "fake npm ci" "npm ci runs"
assert_contains "$LOG" "fake npm run build" "npm run build runs"
assert_eq "$(live "$TB")" "<?php echo 'version 11';" "the new release is live"

section "Node.js installed with nvm is found on the deploy PATH, whatever versions are installed"
for v in 20.11.1 22.11.0 24.18.0; do
    mkdir -p "$HOME_DIR/.nvm/versions/node/v$v/bin"
    printf '#!/bin/sh\necho v%s\n' "$v" > "$HOME_DIR/.nvm/versions/node/v$v/bin/node"
    printf '#!/bin/sh\nif [ "$1" = --version ]; then echo 10.9.0; else echo "nvm npm $*"; fi\n' > "$HOME_DIR/.nvm/versions/node/v$v/bin/npm"
    chmod 755 "$HOME_DIR/.nvm/versions/node/v$v/bin/"*
done
mkdir -p "$HOME_DIR/.nvm/alias" && echo 22 > "$HOME_DIR/.nvm/alias/default"
touch "$WORK/KEEP_PATH"
commit "Node.js from nvm" 12 >/dev/null
runner --site=test-example-test >/dev/null
assert_eq "$(json "$TSTATE" history.0.status)" success "deploys with nvm's Node.js without changes to the script"
LOG=$(lastlog test-example-test "$TSTATE")
assert_contains "$LOG" "==> Node.js 22.11.0 ($HOME_DIR/.nvm/versions/node/v22.11.0/bin/node), npm 10.9.0" "nvm's default version (22) is used, not the newest (24) or the oldest (20)"
assert_contains "$LOG" "nvm npm ci" "npm comes from the same nvm version"
assert_contains "$LOG" "Toolchain: PHP " "the toolchain line is logged"
assert_contains "$LOG" "Node.js 22.11.0, npm 10.9.0" "and shows nvm's Node.js"
echo "suspended=no" > "$T/da-users/$ME/user.conf"
"$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/dispatcher.php" --foreground
assert_eq "$(json "$STATUS" nvm.version)" 22.11.0 "the runner reports the user's nvm Node.js for the admin overview"
assert_eq "$(json "$STATUS" nvm.npm)" true "and that npm is next to it"

section "User interface (JSON API)"
HTML=$(ui index)
assert_contains "$HTML" 'id="gd-boot"' "pages render the app shell"
assert_contains "$HTML" '"area":"user","base":"/CMD_PLUGINS/plugin","api":"/CMD_PLUGINS/plugin/api.raw"' "boot data points the app at the API"
assert_contains "$(ui site "site=test-example-test")" 'id="gd-app"' "every page returns the shell"
OUT=$(api overview)
assert_contains "$OUT" $'HTTP/1.1 200 OK\nContent-Type: application/json' "api.raw prints its own headers"
assert_contains "$OUT" '"hostname":"test.example.test"' "overview lists the testing site"
assert_contains "$OUT" '"hostname":"example.test"' "overview lists the production site"
assert_eq "$(jget "$OUT" ok)" true "responses carry ok:true"
OUT=$(api site "site=test-example-test")
assert_eq "$(jget "$OUT" site.docroot_path)" "$TB/current/public" "exact document root path is provided"
assert_eq "$(jget "$OUT" docroot_rule.domain)" "example.test" "the httpd rule for a subdomain goes in the parent domain"
assert_eq "$(jget "$OUT" docroot_rule.snippet)" "|*if SUB=\"test\"|"$'\n'"|?DOCROOT=$TB/current/public|"$'\n'"|*endif|" "the httpd rule sets the document root of that subdomain only"
assert_contains "$OUT" '"current":false,"can_activate":true' "older releases can be rolled back"
assert_contains "$(api site "site=nope")" "HTTP/1.1 404" "unknown sites are a 404"
OUT=$(api site_form "site=test-example-test")
assert_contains "$(jget "$OUT" node.path)" "$HOME_DIR/.local/bin:$HOME_DIR/bin:$HOME_DIR/.nvm/versions/node/v22.11.0/bin:/usr/local/bin" "the site form checks Node.js on the deploy PATH, nvm's included"
assert_eq "$(jget "$OUT" node.node.path)" "$HOME_DIR/.nvm/versions/node/v22.11.0/bin/node" "the site form finds nvm's Node.js"
assert_eq "$(jget "$OUT" outdated_script)" false "a custom script is not mistaken for the previous default"
assert_eq "$(jget "$OUT" node.min_major)" 22 "the site form knows the minimum Node.js version"
assert_eq "$(jget "$OUT" shared_dir_locked)" true "a deployed site's shared directory is locked"
assert_eq "$(jget "$OUT" site.shared_dir)" shared "sites saved without the setting use shared/"
LOGID=$(json "$TSTATE" history.0.id)
OUT=$(api log "site=test-example-test&id=$LOGID")
assert_contains "$OUT" '"chunk":"[' "log returns the tail of the log"
OUT=$(api log "site=test-example-test&id=$LOGID&offset=$(jget "$OUT" offset)")
assert_eq "$(jget "$OUT" chunk)" "" "polling from the end of the log returns nothing new"
CSRF=$(jget "$(api csrf)" csrf)
[ -n "$CSRF" ] && pass "the API hands out a CSRF token" || fail "no csrf token"
OUT=$(api save_token "" '{"token":"test_token_0123456789abcdef"}')
assert_contains "$OUT" "GitHub token saved." "token saved after GitHub accepted it"
assert_eq "$(stat -c %a "$DATA/credentials.json")" 600 "credentials.json is private"
OUT=$(api save_token "" '{"token":"ghp_wrongwrongwrongwrongwrong"}')
assert_contains "$OUT" "HTTP/1.1 422" "invalid token is refused"
assert_contains "$OUT" "rejected the token" "the refusal explains why"
OUT=$(api set_auto "" '{"site":"test-example-test","enabled":false}' bad)
assert_contains "$OUT" '"code":"csrf"' "invalid CSRF token is rejected"
OUT=$(apiraw user "action=set_auto" "csrf=$CSRF&amp;payload=$(b64url '{"site":"test-example-test","enabled":false}')")
assert_contains "$OUT" "Automatic deployments paused" "toggle works (entity-encoded POST)"
assert_eq "$(json "$DATA/sites.json" sites.test-example-test.auto_deploy)" false "auto-deploy saved"
OUT=$(QUERY_STRING=action=set_auto POST= REQUEST_METHOD=POST USERNAME=$ME "$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/app/user.php" api)
assert_contains "$OUT" '"code":"no_post_data"' "a POST without data is explained, not mistaken for an expired session"
assert_contains "$(api set_auto)" '"code":"no_post_data"' "writes are refused over GET"
section "Slack notifications"
SLACKLOG=$T/fake/slack.log
slackcount() { [ -f "$SLACKLOG" ] && wc -l < "$SLACKLOG" | tr -d ' ' || echo 0; }
slacklast() { tail -n 1 "$SLACKLOG"; }
queue() { echo "$1" > "$DATA/queue/test-example-test.json"; runner --site=test-example-test >/dev/null; }
assert_eq "$(slackcount)" 0 "nothing was sent to Slack without a webhook"
OUT=$(api save_slack "" '{"webhook":"https://evil.test/services/T1/B1/abc","panel_url":"https://da.test:2222/x"}')
assert_contains "$OUT" '"webhook":"Use an incoming webhook URL' "webhooks on other hosts are refused"
assert_contains "$OUT" '"panel_url":"Use only the address' "a DirectAdmin address with a path is refused"
assert_contains "$(api test_slack "" '{}')" "Save a Slack webhook first" "no test message without a webhook"
OUT=$(api save_slack "" '{"webhook":"https://hooks.slack.com/services/T1/B1/globalSecret","panel_url":"https://DA.test:2222/"}')
assert_contains "$OUT" '"webhook":"https://hooks.slack.com/services/…cret","panel_url":"https://da.test:2222"' "the webhook is saved and returned masked"
assert_eq "$(json "$DATA/credentials.json" default)" test_token_0123456789abcdef "the GitHub token is kept"
api save_token "" '{"token":"test_token_0123456789abcdef"}' >/dev/null
assert_eq "$(json "$DATA/credentials.json" slack.default)" https://hooks.slack.com/services/T1/B1/globalSecret "saving a GitHub token keeps the webhook"
assert_eq "$(stat -c %a "$DATA/credentials.json")" 600 "credentials.json is still private"
assert_contains "$(api test_slack "" '{}')" "Test message sent" "a test message is sent"
assert_contains "$(slacklast)" '"path":"/services/T1/B1/globalSecret"' "to the saved webhook"
N=$(slackcount)
queue '{"action":"deploy"}'
assert_eq "$(slackcount)" "$((N + 1))" "a deployment sends one message"
assert_contains "$(slacklast)" "was deployed to *test.example.test*" "that says it was deployed"
assert_contains "$(slacklast)" "<https://da.test:2222/CMD_PLUGINS/plugin/log.html?site=test-example-test&amp;id=$(json "$TSTATE" history.0.id)|View log in DirectAdmin>" "and links to its log in DirectAdmin"
queue "{\"action\":\"rollback\",\"release\":\"$(ls "$TB/releases" | sort | tail -n 2 | head -n 1)\"}"
assert_contains "$(slacklast)" "was rolled back to" "a rollback is reported"
queue '{"action":"rollback","release":"nope"}'
assert_contains "$(slacklast)" "Rollback of *test.example.test* to nope failed" "a failed rollback is reported"
json "$DATA/credentials.json" slack.sites --set '{"test-example-test":"https://hooks.slack.com/services/T1/B2/siteSecret"}'
json "$DATA/sites.json" sites.test-example-test.slack_notify --set '"failures"'
N=$(slackcount)
queue '{"action":"deploy"}'
assert_eq "$(json "$TSTATE" history.0.status)" success "a deployment succeeds"
assert_eq "$(slackcount)" "$N" "and is not reported with Failures only"
queue '{"action":"deploy_ref","ref":"0000000000"}'
assert_eq "$(slackcount)" "$((N + 1))" "a failure is reported once"
assert_contains "$(slacklast)" '"path":"/services/T1/B2/siteSecret"' "to the site's own webhook instead of the global one"
assert_contains "$(slacklast)" "*Error:* Could not find commit 0000000000" "with the reason"
json "$TSTATE" history.0.status --set '"running"'
json "$TSTATE" running --set '{"id":"x","started_at":1}'
runner --site=test-example-test >/dev/null
assert_contains "$(slacklast)" "The deployment was interrupted." "an interrupted deployment is reported"
json "$DATA/sites.json" sites.test-example-test.slack_notify --set '"all"'
json "$DATA/credentials.json" slack.sites --set '{"test-example-test":"https://hooks.slack.com/services/T1/B2/Gone"}'
queue '{"action":"deploy"}'
assert_eq "$(json "$TSTATE" history.0.status)" success "a deleted webhook does not fail the deployment"
OUT=$(api site "site=test-example-test")
assert_contains "$(jget "$OUT" slack_error.message)" "Slack no longer accepts this webhook (404, no_service)" "the site page says why Slack failed"
assert_not_contains "$OUT" "B2/Gone" "without showing the webhook"
GIT_DEPLOY_SLACK_BASE=http://127.0.0.1:1 queue '{"action":"deploy"}'
assert_eq "$(json "$TSTATE" history.0.status)" success "an unreachable Slack does not fail the deployment"
assert_contains "$(json "$TSTATE" slack_error.message)" "Could not reach Slack" "and is remembered"
json "$DATA/credentials.json" slack.sites --set '{}'
assert_eq "$(jget "$(api site "site=test-example-test")" slack_error)" null "the error of a replaced webhook is not shown"
N=$(slackcount)
queue '{"action":"deploy"}'
assert_eq "$(slackcount)" "$((N + 1))" "without its own webhook the site uses the global one again"
assert_eq "$(json "$TSTATE" slack_error)" null "a delivered message clears the error"
assert_contains "$(api remove_slack "" '{}')" "Slack webhook removed" "the webhook can be removed"

section "User interface (JSON API), continued"
mkdir -p "$HOME_DIR/domains/other.test"
SCRIPT=$'$CREATE_RELEASE()\ncd $DEPLOY_RELEASE_DIRECTORY\necho "a & b < c" \'q\' %2B ü\n$ACTIVATE_RELEASE()\n'
site_payload() { # hostname repo branch [script] [site id]
    H="$1" R="$2" B="$3" S="${4:-}" I="${5:-}" "$PHP" -r 'echo json_encode(["site" => getenv("I"), "hostname" => getenv("H"), "environment" => "testing", "repo" => getenv("R"), "branch" => getenv("B"), "auto_deploy" => true, "php" => "default", "web_dir" => "public", "shared_paths" => ".env", "keep_releases" => 4, "base_path" => "", "script" => getenv("S")]);'
}
OUT=$(api save_site "" "$(site_payload other.test https://github.com/acme/app.git main "$SCRIPT")")
assert_contains "$OUT" "Site created" "new site created through the API"
assert_eq "$(jget "$OUT" site.id)" other-test "the new site id is returned"
assert_eq "$(json "$DATA/sites.json" sites.other-test.base_path)" "$HOME_DIR/domains/other.test" "default base path"
OUT=$(api save_site "" '{"site":"other-test","hostname":"other.test","environment":"testing","repo":"acme/app","branch":"main","web_dir":"public","shared_paths":".env","keep_releases":4,"base_path":"~/domains/other.test","script":"","slack_notify":"failures","slack_webhook":"https://hooks.slack.com/services/T1/B3/other","panel_url":"https://second.test:2222"}')
assert_contains "$OUT" "Site saved" "a site can be saved with its own webhook"
OUT=$(api site_form "site=other-test")
assert_eq "$(jget "$OUT" slack_webhook),$(jget "$OUT" site.slack_notify)" "https://hooks.slack.com/services/…ther,failures" "the form shows it masked, with the choice"
assert_eq "$(json "$DATA/credentials.json" slack.panel)" https://da.test:2222 "the saved DirectAdmin address is kept"
OUT=$(api save_site "" "$(site_payload other.test acme/app main "$SCRIPT" other-test)")
assert_contains "$OUT" "Site saved" "a client that does not know the Slack fields can save"
assert_eq "$(json "$DATA/sites.json" sites.other-test.slack_notify)" failures "and keeps the Slack choice"
assert_eq "$(json "$DATA/sites.json" sites.other-test.repo)" "acme/app" "repository URL normalised"
assert_eq "$(json "$DATA/sites.json" sites.other-test.script)" "${SCRIPT%$'\n'}" "deploy script survived the round trip byte-for-byte"
OUT=$(api save_site "" "$(site_payload evil.test acme/missing main)")
assert_contains "$OUT" "HTTP/1.1 422" "validation errors are a 422"
assert_contains "$OUT" '"hostname":"This is not one of your domains' "foreign hostnames are refused with a field error"
OUT=$(api save_site "" "$(site_payload sub.other.test acme/missing main)")
assert_contains "$OUT" "was not found" "inaccessible repositories are refused"
OUT=$(api save_site "" "$(site_payload sub.other.test acme/app nope)")
assert_contains "$OUT" '"branch":"Branch nope was not found' "missing branches are refused on the branch field"
OUT=$(api check_repo "" '{"repo":"acme/app","environment":"testing","branch":"main"}')
assert_contains "$OUT" "acme/app is accessible. Branch main found" "the live repository check reports access"
OUT=$(api check_repo "" '{"repo":"acme/app","environment":"testing","branch":"nope"}')
assert_contains "$OUT" '"branch":"Branch nope was not found' "the live repository check reports a missing branch"
OUT=$(api check_repo "" '{"repo":"acme/app","environment":"staging","branch":"dev"}')
assert_contains "$OUT" "acme/app is accessible. Latest pre-release on dev: v1.2.0-rc1." "the live check of a staging site names the newest pre-release on its branch"
OUT=$(api check_repo "" '{"repo":"acme/app","environment":"staging","branch":""}')
assert_contains "$OUT" "acme/app is accessible. Latest pre-release: v2.0.0-rc1." "without a branch, it names the newest pre-release"
OUT=$(api check_repo "" '{"repo":"acme/app","environment":"staging","branch":"nope"}')
assert_contains "$OUT" '"branch":"Branch nope was not found' "and reports a missing branch"
OUT=$(api deploy "" '{"site":"other-test"}')
assert_contains "$OUT" "Deployment queued" "Deploy now queues a request"
assert_eq "$(json "$DATA/queue/other-test.json" action)" deploy "queue file written"
OUT=$(api deploy "" '{"site":"other-test"}')
assert_contains "$OUT" "HTTP/1.1 409" "a second request while one is queued is a conflict"
assert_contains "$(api cancel_queue "" '{"site":"other-test"}')" '"cancelled":true' "a queued action can be cancelled"
assert_contains "$(api deploy "" '{"site":"other-test"}')" "Deployment queued" "and queued again"
OUT=$(api check_docroot "" '{"site":"test-example-test"}')
assert_contains "$OUT" "does not serve files from" "document root check reports a mismatch"
assert_eq "$(jget "$OUT" docroot.ok)" false "the mismatch is a result, not an error"
DPORT=$(( PORT + 1 ))
"$PHP" -S "127.0.0.1:$DPORT" -t "$TB/current/public" >/dev/null 2>&1 &
DOCROOT_PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$DPORT/" && break; sleep 0.1; done
OUT=$(GIT_DEPLOY_DOCROOT_URL=http://127.0.0.1:$DPORT api check_docroot "" '{"site":"test-example-test"}')
kill "$DOCROOT_PID" 2>/dev/null || true
assert_contains "$OUT" "test.example.test serves files from $TB/current/public" "document root check passes when the domain serves current/public"
assert_eq "$(json "$TSTATE" docroot.ok)" true "verification is remembered"
assert_eq "$(jget "$(api site "site=test-example-test")" docroot.ok)" true "the site reports the verified document root"
[ -z "$(ls "$TB/current/public" | grep laravel-github-deploy-check || true)" ] && pass "check file was removed" || fail "check file left behind"
OUT=$(api save_env "" "$(printf '{"site":"test-example-test","content":%s}' "$("$PHP" -r 'echo json_encode("APP_KEY=base64:abc+/=\r\nDB=x & ü");')")")
assert_eq "$(cat "$TB/shared/.env")" $'APP_KEY=base64:abc+/=\nDB=x & ü' ".env editor writes shared/.env byte-for-byte (line endings normalised)"
assert_eq "$(jget "$(api env "site=test-example-test")" content)" $'APP_KEY=base64:abc+/=\nDB=x & ü' ".env is read back unchanged"
assert_eq "$(jget "$(api env "site=example-test")" path)" "$PB/.env" "without a shared directory, the .env editor edits the base path's .env"
BIG=$("$PHP" -r 'echo json_encode(["site" => "test-example-test", "content" => str_repeat("x", 70000)]);')
assert_contains "$(api save_env "" "$BIG")" "too large" "oversized .env files are refused"
LOGS=$TB/shared/storage/logs
printf '[2026-11-26 10:00:00] testing.INFO: yesterday\n' > "$LOGS/laravel-2026-11-26.log"
touch -d '1 hour ago' "$LOGS/laravel-2026-11-26.log"
printf '[2026-11-27 10:00:00] testing.INFO: one\n[2026-11-27 10:00:01] testing.ERROR: two\n' > "$LOGS/laravel.log"
OUT=$(api app_log "site=test-example-test")
assert_eq "$(jget "$OUT" dir)" "$(cd "$LOGS" && pwd -P)" "Laravel logs are read from the live release's storage/logs (shared/)"
assert_eq "$(jget "$OUT" files.0.name),$(jget "$OUT" files.1.name),$(jget "$OUT" files.2.name)" "laravel.log,laravel-2026-11-26.log,null" "only *.log files are listed, newest first"
assert_eq "$(jget "$OUT" file)" laravel.log "without a file, the newest log is shown"
assert_eq "$(jget "$OUT" chunk)" $'[2026-11-27 10:00:00] testing.INFO: one\n[2026-11-27 10:00:01] testing.ERROR: two' "its tail is returned"
printf '[2026-11-27 10:00:02] testing.INFO: three\n' >> "$LOGS/laravel.log"
OUT=$(api app_log "site=test-example-test&file=laravel.log&offset=$(jget "$OUT" offset)")
assert_eq "$(jget "$OUT" chunk)" '[2026-11-27 10:00:02] testing.INFO: three' "following a Laravel log returns only the new lines"
assert_eq "$(jget "$(api app_log "site=test-example-test&file=laravel-2026-11-26.log")" chunk)" '[2026-11-26 10:00:00] testing.INFO: yesterday' "an older log file can be chosen"
assert_contains "$(api app_log "site=test-example-test&file=../../.env")" '"code":"no_log_file"' "paths outside storage/logs are refused"
assert_contains "$(api app_log "site=test-example-test&file=.gitignore")" '"code":"no_log_file"' "files other than *.log are refused"
mv "$LOGS" "$LOGS.away"
OUT=$(api app_log "site=test-example-test")
assert_eq "$(jget "$OUT" exists),$(jget "$OUT" files),$(jget "$OUT" file)" "false,[],null" "a missing storage/logs is reported, not an error"
mv "$LOGS.away" "$LOGS"
assert_eq "$(cat "$LOGS/laravel.log" | wc -l | tr -d ' ')" 3 "reading Laravel logs leaves them untouched"

section "Artisan commands"
cmd_wait() { # site id: wait until the command has finished, print its command_log response
    local out
    for _ in $(seq 1 100); do
        out=$(api command_log "site=$1&id=$2")
        [ "$(jget "$out" running)" = false ] && break
        sleep 0.1
    done
    printf '%s' "$out"
}
OUT=$(api run_command "" '{"site":"test-example-test","command":"php artisan about"}')
CID=$(jget "$OUT" command.id)
assert_eq "$(jget "$OUT" command.status)" running "a command starts at once"
OUT=$(cmd_wait test-example-test "$CID")
assert_contains "$(jget "$OUT" chunk)" "artisan about --no-interaction --no-ansi in $TB/releases/$(json "$TSTATE" history.0.release)" "it runs php artisan in the live release, without interaction"
assert_eq "$(jget "$OUT" entry.status),$(jget "$OUT" entry.exit_code)" "success,0" "its success is recorded"
OUT=$(api commands "site=test-example-test")
assert_eq "$(jget "$OUT" history.0.command),$(jget "$OUT" running),$(jget "$OUT" available)" "php artisan about,null,true" "the command page lists it"
OUT=$(cmd_wait test-example-test "$(jget "$(api run_command "" '{"site":"test-example-test","command":"args \"a b\" $HOME;id"}')" command.id)")
assert_contains "$(jget "$OUT" chunk)" '["args","--no-interaction","--no-ansi","a b","$HOME;id"]' "arguments are passed as typed, without a shell"
OUT=$(cmd_wait test-example-test "$(jget "$(api run_command "" '{"site":"test-example-test","command":"fail"}')" command.id)")
assert_eq "$(jget "$OUT" entry.status),$(jget "$OUT" entry.exit_code)" "failed,3" "a failing command is recorded with its exit code"
assert_contains "$(api run_command "" '{"site":"test-example-test","command":"tinker"}')" 'cannot run here' "interactive commands are refused"
assert_contains "$(api run_command "" '{"site":"test-example-test","command":"about\nid"}')" 'single line' "one line only"
OUT=$(api run_command "" '{"site":"example-test","command":"migrate:fresh"}')
assert_contains "$OUT" '"confirm":"Type example.test to confirm."' "destructive commands on production need the hostname"
OUT=$(api run_command "" '{"site":"example-test","command":"migrate:fresh","confirm":"example.test"}')
OUT=$(cmd_wait example-test "$(jget "$OUT" command.id)")
assert_eq "$(jget "$OUT" entry.status),$(jget "$OUT" entry.command)" "success,php artisan migrate:fresh --force" "and run once it is typed"
assert_contains "$(jget "$OUT" chunk)" "artisan migrate:fresh --no-interaction --no-ansi --force in" "with --force, so Laravel does not cancel it in production"
OUT=$(api run_command "" '{"site":"test-example-test","command":"slow"}')
CID=$(jget "$OUT" command.id)
assert_contains "$(api run_command "" '{"site":"test-example-test","command":"about"}')" '"code":"busy"' "one command per site at a time"
assert_contains "$(api delete_site "" '{"site":"test-example-test","confirm":"test.example.test"}')" 'An Artisan command is running' "a site cannot be removed while a command runs"
DEPLOYS=$(json "$TSTATE" history.0.id)
echo '{"action":"deploy","requested_at":1}' > "$DATA/queue/test-example-test.json"
runner --site=test-example-test >/dev/null
assert_eq "$(json "$TSTATE" history.0.id),$([ -f "$DATA/queue/test-example-test.json" ] && echo queued)" "$DEPLOYS,queued" "a queued deployment waits while a command runs"
assert_eq "$(jget "$(api site "site=test-example-test")" command.id)" "$CID" "and the site says which command it waits for"
for _ in $(seq 1 50); do [ "$(json "$TSTATE" command_running.pgid)" != null ] && break; sleep 0.1; done
assert_contains "$(api stop_command "" "{\"site\":\"test-example-test\",\"id\":\"$CID\"}")" 'Stopping' "a running command can be stopped"
OUT=$(cmd_wait test-example-test "$CID")
assert_eq "$(jget "$OUT" entry.status)" stopped "and is recorded as stopped"
assert_not_contains "$(jget "$OUT" chunk)" "artisan slow --no-interaction" "the command was killed before it finished"
runner --site=test-example-test >/dev/null
assert_eq "$([ -f "$DATA/queue/test-example-test.json" ] && echo queued),$(json "$TSTATE" history.0.status)" ",success" "the queued deployment runs once the command has ended"
OUT=$(api run_command "" '{"site":"test-example-test","command":"about"}')
assert_eq "$(jget "$(cmd_wait test-example-test "$(jget "$OUT" command.id)")" entry.status)" success "commands run in the new release"
"$PHP" -r '$f = $argv[1]; $s = json_decode(file_get_contents($f), true); array_unshift($s["commands"], ["id" => "cmd-20000101000000", "command" => "php artisan x", "status" => "running", "started_at" => time() - 60]); $s["command_running"] = ["id" => "cmd-20000101000000", "started_at" => time() - 60, "pgid" => null, "stop_requested" => false]; file_put_contents($f, json_encode($s));' "$TSTATE"
OUT=$(api commands "site=test-example-test")
assert_eq "$(jget "$OUT" running),$(jget "$OUT" history.0.status)" "null,failed" "a command whose process is gone is marked interrupted"

OUT=$(api delete_site "" '{"site":"other-test","confirm":"wrong"}')
assert_contains "$OUT" '"confirm":"Type other.test to confirm."' "removing a site requires typing its name"
mkdir -p "$T/plugin-data/access" && echo deny > "$T/plugin-data/access/$ME"
assert_contains "$(ui index)" "not enabled for your account" "admin deny override blocks the UI"
assert_contains "$(api overview)" '"code":"disabled"' "and the API"
rm "$T/plugin-data/access/$ME"

section "Application directory: only a folder of the repository is deployed"
MONO=$T/mono
git init --quiet --bare "$T/remotes/acme/mono.git"
git -C "$T/remotes/acme/mono.git" symbolic-ref HEAD refs/heads/main
git init --quiet -b main "$MONO"
git -C "$MONO" config user.email dev@example.test
git -C "$MONO" config user.name "Dev Eloper"
git -C "$MONO" remote add origin "$T/remotes/acme/mono.git"
mkdir -p "$MONO/website/public" "$MONO/website/storage/logs" "$MONO/docs"
touch "$MONO/website/storage/logs/.gitignore"
echo "APP_NAME=Mono" > "$MONO/website/.env.example"
cp "$WORK/artisan" "$MONO/website/artisan"
echo "# Monorepo" > "$MONO/README.md"
echo "notes" > "$MONO/docs/notes.md"
mono_commit() { # message, version
    echo "<?php echo 'mono $2';" > "$MONO/website/public/index.php"
    git -C "$MONO" add -A
    git -C "$MONO" commit --quiet -m "$1"
    git -C "$MONO" push --quiet origin main 2>/dev/null
    git -C "$MONO" rev-parse HEAD
}
MSHA1=$(mono_commit "Monorepo" 1)
mkdir -p "$HOME_DIR/domains/mono.test"
MB=$HOME_DIR/domains/mono.test
MSTATE=$DATA/state/mono-test.json
MSCRIPT=$'$CREATE_RELEASE()\ncd $DEPLOY_RELEASE_DIRECTORY\ntest -f artisan\ntest -f public/index.php\n$ACTIVATE_RELEASE()\n$RESTART_QUEUES()\n'
OUT=$(api save_site "" "$(S="$MSCRIPT" "$PHP" -r 'echo json_encode(["site" => getenv("I"), "hostname" => "mono.test", "environment" => "testing", "repo" => "acme/mono", "branch" => "main", "auto_deploy" => true, "php" => "default", "app_dir" => "/website/", "web_dir" => "public", "shared_paths" => ".env\nstorage", "shared_dir" => "shared", "keep_releases" => 3, "base_path" => "", "script" => getenv("S")]);')")
assert_contains "$OUT" "Site created" "a site with an application directory is created through the API"
assert_eq "$(json "$DATA/sites.json" sites.mono-test.app_dir)" website "the application directory is saved without slashes"
runner --site=mono-test >/dev/null
assert_eq "$(json "$MSTATE" history.0.status)" success "deployment succeeded"
assert_eq "$(live "$MB")" "<?php echo 'mono 1';" "current serves website/public"
[ -f "$MB/current/artisan" ] && pass "artisan is at the release root" || fail "artisan is not at the release root"
[ ! -e "$MB/current/website" ] && [ ! -e "$MB/current/README.md" ] && [ ! -e "$MB/current/docs" ] \
    && pass "the rest of the repository is not deployed" || fail "files outside website/ were deployed" "$(ls -A "$MB/current")"
[ ! -e "$MB/current/.git" ] && pass "the release has no .git" || fail "the release has a .git"
assert_eq "$(readlink "$MB/current/.env")" "../../shared/.env" ".env is linked to shared/"
assert_eq "$(cat "$MB/shared/.env")" "APP_NAME=Mono" "shared/.env was created from website/.env.example"
assert_eq "$(readlink "$MB/current/storage")" "../../shared/storage" "storage is linked to shared/"
assert_eq "$(cat "$MB/current/REVISION")" "$MSHA1" "REVISION contains the commit"
LOG=$(lastlog mono-test "$MSTATE")
assert_contains "$LOG" "Deploying only website/ from the repository" "the log says which folder was deployed"
assert_contains "$LOG" "artisan queue:restart in $MB/releases/$(json "$MSTATE" history.0.release)" "\$RESTART_QUEUES() finds artisan in the release"
assert_eq "$(ls -A "$MB/releases" | grep -c checkout || true)" 0 "the temporary checkout is removed"
assert_eq "$(jget "$(api env "site=mono-test")" exists)" true "the .env editor finds shared/.env"
assert_eq "$(jget "$(api app_log "site=mono-test")" exists)" true "the log viewer finds storage/logs"
json "$DATA/sites.json" sites.mono-test.app_dir --set '"missing"'
mono_commit "Second" 2 >/dev/null
runner --site=mono-test >/dev/null
assert_eq "$(json "$MSTATE" history.0.status)" failed "a missing application directory fails the deployment"
assert_contains "$(json "$MSTATE" history.0.error)" "missing/ does not exist in commit" "the error names the folder"
assert_eq "$(live "$MB")" "<?php echo 'mono 1';" "the previous release stays live"
assert_eq "$(releases "$MB")" 1 "the failed release was removed"
assert_eq "$(ls -A "$MB/releases" | grep -c checkout || true)" 0 "and so was its checkout"

section "Base path with a real 'current' directory"
mkdir -p "$HOME_DIR/domains/other.test/current"
runner --site=other-test >/dev/null
assert_eq "$(json "$DATA/state/other-test.json" history.0.status)" failed "deployment refused"
assert_contains "$(json "$DATA/state/other-test.json" history.0.error)" "is not a symlink" "clear error shown in the history"
[ -d "$HOME_DIR/domains/other.test/current" ] && pass "existing directory left untouched" || fail "current directory was removed"

section "Installed under a different folder name"
ALT=$T/plugins/laravel_github_deploy-0.1.0
mkdir -p "$T/plugins" && cp -r "$PLUGIN" "$ALT"
sed -i "s#/usr/local/bin/php#$PHP#" "$ALT"/user/* "$ALT"/admin/*
chmod 755 "$ALT"/user/* "$ALT"/admin/* # as install.sh does; the checkout may not carry the exec bits
HTML=$(cd / && QUERY_STRING= POST= USERNAME=$ME "$ALT/user/index.html")
assert_contains "$HTML" '"base":"/CMD_PLUGINS/laravel_github_deploy-0.1.0"' "user pages know the actual folder name"
assert_contains "$HTML" '"api":"/CMD_PLUGINS/laravel_github_deploy-0.1.0/api.raw"' "the app calls the API in the actual folder"
if [ -f "$PLUGIN/images/app.js" ]; then
    assert_contains "$HTML" '/CMD_PLUGINS/laravel_github_deploy-0.1.0/images/app.js?v=' "assets load from the actual folder name, with a cache-busting hash"
fi
OUT=$(cd / && QUERY_STRING=action=overview POST= USERNAME=$ME "$ALT/user/api.raw")
assert_contains "$OUT" $'HTTP/1.1 200 OK\nContent-Type: application/json' "user/api.raw works through its wrapper"
HTML=$(cd /tmp && QUERY_STRING= POST= "$ALT/admin/index.html")
assert_contains "$HTML" '"api":"/CMD_PLUGINS_ADMIN/laravel_github_deploy-0.1.0/api.raw"' "admin app calls the API in the actual folder"

section "Admin interface (JSON API)"
HTML=$(QUERY_STRING= POST= "$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/app/admin.php" index)
assert_contains "$HTML" '"area":"admin"' "admin page renders the app shell"
OUT=$(adminapi overview)
assert_contains "$OUT" '"hostname":"test.example.test"' "overview lists user sites"
assert_contains "$OUT" '"label":"Plugin version"' "diagnostics are included"
assert_contains "$OUT" '"label":"Node.js"' "diagnostics report Node.js"
assert_contains "$OUT" '"label":"npm"' "diagnostics report npm"
assert_contains "$OUT" "$ME 22.11.0" "the Node.js row names the Node.js the user installed with nvm, which the admin account cannot see"
assert_contains "$OUT" '"last_run":' "cron status is included"
ACSRF=$(jget "$(adminapi csrf)" csrf)
OUT=$(adminapi save_settings '{"poll_interval":0}')
assert_contains "$OUT" '"poll_interval":"Must be a number between 1 and 60."' "invalid settings are refused per field"
OUT=$(adminapi save_settings '{"poll_interval":7,"reload_fpm":false}')
assert_contains "$OUT" "Settings saved" "settings saved"
assert_eq "$(json "$T/plugin-data/settings.json" poll_interval)" 7 "poll interval stored"
assert_eq "$(json "$T/plugin-data/settings.json" reload_fpm)" false "checkbox stored"
assert_contains "$(adminapi set_access '{"user":"nobody-here","value":"allow"}')" "There is no DirectAdmin user nobody-here" "unknown users are refused"
OUT=$(adminapi set_access "{\"user\":\"$ME\",\"value\":\"deny\"}")
assert_contains "$OUT" "can no longer use" "access can be denied"
assert_contains "$(api overview)" '"code":"disabled"' "the denied user is blocked"
assert_contains "$(adminapi remove_access "{\"user\":\"$ME\"}")" "Override for $ME removed" "override removed"
assert_contains "$(api overview)" '"ok":true' "the user can use the plugin again"
OUT=$(adminapi overview)
assert_contains "$OUT" '"permission_fix":null' "a writable data directory needs no fix"
assert_contains "$OUT" '"status_readable":true' "the admin account can read the status files"
if [ "$(id -u)" != 0 ]; then # root ignores the mode
    chmod 555 "$T/plugin-data"
    OUT=$(adminapi overview)
    assert_contains "$OUT" '"writable":false' "an unwritable data directory is reported"
    assert_contains "$OUT" '"permission_fix":"install"' "with install.sh as the fix when it belongs to the admin account"
    assert_contains "$OUT" 'NOT writable: owned by' "and in the diagnostics"
    OUT=$(adminapi save_settings '{"poll_interval":9}')
    assert_contains "$OUT" '"code":"not_writable"' "settings are refused while it is not writable"
    assert_contains "$OUT" "scripts/install.sh as root" "the refusal names the fix"
    assert_eq "$(json "$T/plugin-data/settings.json" poll_interval)" 7 "nothing was saved"
    chmod 755 "$T/plugin-data"
fi

section "Admin override for Node.js and npm"
mkdir -p "$T/admin-node/bin"
printf '#!/bin/sh\necho v20.11.1\n' > "$T/admin-node/bin/node-20"
printf '#!/bin/sh\necho v22.5.0\n' > "$T/admin-node/bin/node-22"
printf '#!/bin/sh\nif [ "$1" = --version ]; then echo 10.8.0; else echo "admin npm $*"; fi\n' > "$T/admin-node/bin/npm-22"
chmod 755 "$T"/admin-node/bin/*
assert_contains "$(adminapi save_settings '{"node_path":"bin/node-22"}')" '"node_path":"Enter an absolute path' "a relative Node.js path is refused"
OUT=$(adminapi save_settings "{\"node_path\":\"$T/admin-node/bin/node-20\"}")
assert_contains "$OUT" "HTTP/1.1 422" "a Node.js older than 22 is refused when saving"
assert_contains "$OUT" "This is Node.js 20.11.1; deploy scripts need 22 or newer." "the refusal names the version found"
assert_eq "$(json "$T/plugin-data/settings.json" node_path)" "" "nothing was saved"
OUT=$(adminapi save_settings "{\"node_path\":\"$T/admin-node/bin/node-22\"}")
assert_contains "$OUT" "Deploy scripts now use Node.js 22.5.0 ($T/admin-node/bin/node-22) and npm 10.8.0 ($T/admin-node/bin/npm-22)." "the override is run and confirmed (npm-22 found next to node-22)"
assert_eq "$(json "$T/plugin-data/settings.json" node_path)" "$T/admin-node/bin/node-22" "the Node.js path is stored"
assert_contains "$(adminapi overview)" "22.5.0 ($T/admin-node/bin/node-22), set below" "diagnostics show the configured Node.js"
OUT=$(api site_form "site=test-example-test")
assert_eq "$(jget "$OUT" node.node.version)" 22.5.0 "the site form sees the administrator's Node.js"
assert_eq "$(jget "$OUT" node.admin.node)" "$T/admin-node/bin/node-22" "and who set it"
commit "Admin Node.js" 13 >/dev/null
echo '{"action":"deploy"}' > "$DATA/queue/test-example-test.json"
runner --site=test-example-test >/dev/null
assert_eq "$(json "$TSTATE" history.0.status)" success "deploys with the administrator's Node.js"
LOG=$(lastlog test-example-test "$TSTATE")
assert_contains "$LOG" "Set by the administrator: node → $T/admin-node/bin/node-22, npm → $T/admin-node/bin/npm-22" "the log says the administrator set them"
assert_contains "$LOG" "Node.js 22.5.0, npm 10.8.0" "the toolchain line shows the override"
assert_contains "$LOG" "==> Node.js 22.5.0 ($T/admin-node/bin/node-22), npm 10.8.0" "\$REQUIRE_NODE() uses it, ahead of the user's nvm"
assert_contains "$LOG" "admin npm ci" "npm ci runs the administrator's npm"
assert_contains "$(adminapi save_settings '{"node_path":"","npm_path":""}')" "Deploy scripts find Node.js and npm on PATH again." "clearing the override is confirmed"
api site_form "site=test-example-test" >/dev/null
[ ! -L "$DATA/node-bin/node" ] && [ ! -L "$DATA/node-bin/npm" ] && pass "the user's node-bin links are removed with the override" || fail "node-bin links left behind"

section "Queue workers (systemd and Supervisor; test mode records systemctl and supervisorctl)"
echo "suspended=no" > "$T/da-users/$ME/user.conf"
mkdir -p "$T/systemd" "$T/supervisor"
export GIT_DEPLOY_SYSTEMD_DIR=$T/systemd GIT_DEPLOY_SUPERVISOR_DIR=$T/supervisor GIT_DEPLOY_WORKERS_CTL_LOG=$T/ctl.log
dispatch() { "$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/dispatcher.php" --foreground; }
worker_payload() { # workers-json: the testing site as saved, with these worker groups
    W="$1" F="$DATA/sites.json" "$PHP" -r '$s = json_decode(file_get_contents(getenv("F")), true)["sites"]["test-example-test"]; $s["site"] = $s["id"]; $s["shared_paths"] = implode("\n", $s["shared_paths"]); $s["workers"] = json_decode(getenv("W"), true); echo json_encode($s);'
}
assert_eq "$(jget "$(api site_form "site=test-example-test")" workers.backend)" off "workers are off until the admin chooses a process manager"
assert_contains "$(adminapi save_settings '{"workers_backend":"systemd","max_worker_processes":3}')" "Users can now add queue workers" "the admin turns on systemd workers"
assert_contains "$(api save_site "" "$(worker_payload '[{"name":"default","processes":4}]')")" "Your account may run 3 worker processes in all" "the admin's process limit is enforced"
assert_contains "$(api save_site "" "$(worker_payload '[{"name":"default","queues":"high default;rm"}]')")" '"workers.0.queues"' "unsafe queue names are refused per field"
OUT=$(api save_site "" "$(worker_payload '[{"name":"default","queues":"high,default","processes":2},{"name":"mail","queues":"mail","enabled":false}]')")
assert_contains "$OUT" "Queue workers are updated within a minute" "worker groups saved"
assert_eq "$(jget "$(api site "site=test-example-test")" workers.groups.0.state)" pending "the site page shows the change as pending"
dispatch
UNIT=$(ls "$T/systemd")
assert_contains "$UNIT" "lgd-$ME-test-example-test-default-" "a systemd template unit is written for the group"
assert_contains "$(cat "$T/systemd/$UNIT")" "ExecStart=/usr/bin/env -i HOME=$HOME_DIR USER=$ME" "the worker runs as the user with a clean environment"
assert_contains "$(cat "$T/systemd/$UNIT")" "queue-worker.sh $TB $PHP test-example-test-default --queue=high,default" "through the wrapper, in the site's base path"
assert_contains "$(cat "$T/ctl.log")" "systemctl enable --now ${UNIT%@.service}@1.service ${UNIT%@.service}@2.service" "both processes are enabled and started"
OUT=$(api site "site=test-example-test")
assert_eq "$(jget "$OUT" workers.pending)" false "the site page sees the change applied"
assert_eq "$(jget "$OUT" workers.groups.0.running)" 2 "with both processes running"
assert_eq "$(jget "$OUT" workers.groups.1.state)" disabled "a group that is off is shown as off"
assert_eq "$(stat -c %a "$T/plugin-data/workers/$ME.json")" 640 "the status file is readable by the user's group only"
assert_contains "$(adminapi overview)" '"label":"Queue workers","value":"systemd: 2 of 2 processes running (1 account)"' "the admin diagnostics count the workers"
(cd / && HOME=$HOME_DIR sh "$PLUGIN/bin/queue-worker.sh" "$TB" "$PHP" test-example-test-default --tries=1)
assert_contains "$(cat "$DATA/workers/test-example-test-default.log")" "artisan queue:work --tries=1 --no-interaction in $TB/releases/" "the wrapper runs queue:work in the live release and logs as the user"
assert_contains "$(api site "site=test-example-test")" "artisan queue:work --tries=1" "the site page shows the worker log"
rm -f "$T/ctl.log"
assert_contains "$(adminapi save_settings '{"workers_backend":"supervisor"}')" "Queue workers move to Supervisor" "the admin switches to Supervisor"
dispatch
[ -z "$(ls "$T/systemd")" ] && pass "the systemd unit is removed" || fail "systemd unit left behind"
CONF=$(ls "$T/supervisor")
assert_contains "$(cat "$T/supervisor/$CONF")" "numprocs=2" "a Supervisor program replaces it"
assert_contains "$(cat "$T/ctl.log")" "supervisorctl update ${CONF%.conf}" "and Supervisor loads it"
adminapi set_access "{\"user\":\"$ME\",\"value\":\"deny\"}" >/dev/null
dispatch
[ -z "$(ls "$T/supervisor")" ] && pass "workers stop when the user loses access" || fail "program left behind after access was denied"
adminapi remove_access "{\"user\":\"$ME\"}" >/dev/null
dispatch
[ -n "$(ls "$T/supervisor")" ] && pass "and come back with it" || fail "program not restored"
"$PHP" -c "$PLUGIN/php.ini" "$PLUGIN/bin/queue-workers.php" --remove-all
[ -z "$(ls "$T/supervisor")" ] && pass "uninstalling removes every worker" || fail "remove-all left programs behind"

printf '\n\033[32mAll %d checks passed.\033[0m\n' "$PASS"
