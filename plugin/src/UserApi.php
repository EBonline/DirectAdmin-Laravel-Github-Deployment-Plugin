<?php

declare(strict_types=1);

namespace GitDeploy;

/**
 * JSON API of the user-level interface (/CMD_PLUGINS/<plugin>/api.raw). DirectAdmin runs it
 * as the logged-in user, so everything here reads and writes that user's own files only.
 */
final class UserApi extends JsonApi
{
    private const BAD_WEBHOOK = 'Use an incoming webhook URL from Slack, such as https://hooks.slack.com/services/T…/B…/….';
    public const ENV_MAX = 65536;
    private const LOG_TAIL = 512 * 1024;
    private const LOG_CHUNK = 256 * 1024;
    private const APP_LOG_PATTERN = '/^[A-Za-z0-9._-]{1,200}\.log$/';
    private const APP_LOG_FILES = 100;

    private Sites $sites;
    private Credentials $creds;

    public function __construct(
        private Env $env,
        private UserData $ud,
        private Settings $settings,
        Request $req,
        Csrf $csrf,
    ) {
        parent::__construct($req, $csrf);
        $this->sites = new Sites($ud);
        $this->creds = new Credentials($ud);
    }

    protected function reads(): array
    {
        return [
            'overview' => fn (): array => $this->overview(),
            'site' => fn (): array => $this->siteDetail($this->site($this->req->query('site'))),
            'site_form' => fn (): array => $this->siteForm(),
            'refs' => fn (): array => $this->refs(),
            'env' => fn (): array => $this->envFile(),
            'log' => fn (): array => $this->log(),
            'app_log' => fn (): array => $this->appLog(),
            'commands' => fn (): array => $this->commands(),
            'command_log' => fn (): array => $this->commandLog(),
            'settings' => fn (): array => $this->settingsData(),
        ];
    }

    protected function writes(): array
    {
        return [
            'save_site' => fn (array $p): array => $this->saveSite($p),
            'check_repo' => fn (array $p): array => $this->checkRepo($p),
            'delete_site' => fn (array $p): array => $this->deleteSite($p),
            'set_auto' => fn (array $p): array => $this->setAuto($p),
            'deploy' => fn (array $p): array => $this->enqueue($this->site(self::str($p, 'site')), ['action' => 'deploy']),
            'deploy_ref' => fn (array $p): array => $this->deployRef($p),
            'rollback' => fn (array $p): array => $this->rollback($p),
            'cancel_queue' => fn (array $p): array => $this->cancelQueue($p),
            'check_docroot' => fn (array $p): array => $this->checkDocroot($p),
            'save_env' => fn (array $p): array => $this->saveEnv($p),
            'run_command' => fn (array $p): array => $this->runCommand($p),
            'stop_command' => fn (array $p): array => $this->stopCommand($p),
            'save_token' => fn (array $p): array => $this->saveToken($p),
            'remove_token' => fn (array $p): array => $this->removeToken(),
            'save_slack' => fn (array $p): array => $this->saveSlack($p),
            'remove_slack' => fn (array $p): array => $this->removeSlack(),
            'test_slack' => fn (array $p): array => $this->testSlack(),
        ];
    }

    // ---------------------------------------------------------------- reads

    private function overview(): array
    {
        $rows = [];
        foreach ($this->sites->all() as $site) {
            $rows[] = $this->status($site);
        }
        return [
            'sites' => $rows,
            'has_token' => $this->creds->defaultToken() !== null,
            'poll_interval' => $this->settings->int('poll_interval'),
        ];
    }

    private function siteDetail(Site $site): array
    {
        $state = State::read($this->ud, $site->id);
        $releases = new Releases($site->basePath);
        $currentId = $releases->currentId();
        $list = [];
        foreach (array_reverse($releases->all()) as $id) {
            $entry = State::entryForRelease($state, $id);
            $list[] = [
                'id' => $id,
                'entry' => $entry,
                'current' => $id === $currentId,
                'can_activate' => $entry === null || !empty($entry['activated']),
            ];
        }
        return $this->status($site, $state) + [
            'history' => $state['history'],
            'releases' => $list,
            'poll_interval' => $this->settings->int('poll_interval'),
            'deploy_timeout' => $this->settings->int('deploy_timeout'),
            'env_shared' => in_array('.env', $site->sharedPaths, true),
            'env_exists' => is_file($site->sharedDir() . '/.env'),
            'has_token' => $this->creds->tokenFor($site->id) !== null,
            'slack_error' => Slack::lastError($site, $state, $this->creds->slackWebhookFor($site->id)),
            'docroot_rule' => Docroot::httpdRule($site, Domains::forHome($this->ud->home)),
            'workers' => $this->workerStatus($site),
        ];
    }

    /**
     * How the site's queue workers are doing, from the status file root writes every minute
     * (QueueWorkers). Null when workers are off and the site has none.
     */
    private function workerStatus(Site $site): ?array
    {
        $backend = (string) $this->settings->get('workers_backend');
        if ($backend === 'off' && $site->workers === []) {
            return null;
        }
        $file = Store::read(QueueWorkers::statusFile($this->env, $this->ud->user));
        $synced = $backend !== 'off' && ($file['backend'] ?? null) === $backend;
        // Saved settings that root has not picked up yet (it stats sites.json every minute).
        $pending = $backend !== 'off' && (!$synced || ($file['signature'] ?? null) !== QueueWorkers::signature($this->ud->home));
        $groups = [];
        foreach ($site->workers as $g) {
            $st = $synced && is_array($file['sites'][$site->id][$g['name']] ?? null) ? $file['sites'][$site->id][$g['name']] : null;
            $state = match (true) {
                $backend === 'off' => 'off',
                $st !== null => (string) ($st['state'] ?? 'unknown'),
                !$g['enabled'] => 'disabled',
                $pending => 'pending',
                default => 'unknown',
            };
            $groups[] = [
                'name' => $g['name'],
                'enabled' => $g['enabled'],
                'connection' => $g['connection'],
                'queues' => $g['queues'],
                'processes' => $g['processes'],
                'state' => $state,
                'running' => (int) ($st['running'] ?? 0),
                'since' => isset($st['since']) ? (int) $st['since'] : null,
                'restarts' => isset($st['restarts']) ? (int) $st['restarts'] : null,
                'reason' => $backend === 'off' ? 'The administrator has turned queue workers off.' : (isset($st['reason']) ? (string) $st['reason'] : null),
                'log' => self::tailLines($this->ud->workerLogFile($site->id, $g['name']), 30),
            ];
        }
        return [
            'backend' => $backend,
            'backend_label' => Settings::WORKER_BACKENDS[$backend] ?? $backend,
            'pending' => $pending,
            'synced_at' => $synced ? (int) ($file['synced_at'] ?? 0) : null,
            'updated_at' => $synced ? (int) ($file['updated_at'] ?? 0) : null,
            'error' => $synced && is_string($file['error'] ?? null) ? $file['error'] : null,
            'groups' => $groups,
        ];
    }

    /** @return list<string> the last $n lines of a file (empty when it does not exist) */
    private static function tailLines(string $file, int $n): array
    {
        $size = @filesize($file);
        if ($size === false || $size === 0 || is_link($file)) {
            return [];
        }
        $chunk = min($size, 16384);
        $data = (string) @file_get_contents($file, false, null, $size - $chunk, $chunk);
        $lines = explode("\n", rtrim($data, "\n"));
        if ($chunk < $size) {
            array_shift($lines); // partial first line
        }
        return array_map(static fn (string $l): string => substr($l, 0, 1000), array_slice($lines, -$n));
    }

    private function siteForm(): array
    {
        $id = $this->req->query('site');
        $existing = $id !== '' ? $this->site($id) : null;
        if ($existing !== null) {
            $site = $existing;
        } else {
            $site = new Site();
            $site->keepReleases = $this->settings->int('keep_releases');
            $site->script = ScriptBuilder::defaultScript($this->env);
            $site->hostname = strtolower($this->req->query('hostname'));
        }
        $siteToken = $existing !== null ? $this->creds->siteToken($existing->id) : null;
        $siteWebhook = $existing !== null ? $this->creds->siteSlackWebhook($existing->id) : null;
        return [
            'site' => $this->siteDto($site, true),
            'is_new' => $existing === null,
            'domains' => Domains::forHome($this->ud->home),
            'php_versions' => $this->phpVersions(),
            'max_keep' => $this->settings->int('max_keep_releases'),
            'max_shared' => SiteForm::MAX_SHARED,
            // A live release links to the shared paths where they are, so the folder stays (see SiteForm).
            'shared_dir_locked' => $existing !== null && (new Releases($existing->basePath))->currentId() !== null,
            'site_token' => $siteToken !== null ? Credentials::mask($siteToken) : null,
            'has_default_token' => $this->creds->defaultToken() !== null,
            'slack_webhook' => $siteWebhook !== null ? Slack::mask($siteWebhook) : null,
            'has_default_slack' => $this->creds->slackWebhook() !== null,
            'home' => $this->ud->home,
            'default_script' => ScriptBuilder::defaultScript($this->env),
            'outdated_script' => $existing !== null && ScriptBuilder::isPreviousDefault($existing->script),
            'node' => $this->nodeStatus($site),
            'workers' => [
                'backend' => (string) $this->settings->get('workers_backend'),
                'max_processes' => $this->settings->int('max_worker_processes'),
                'used_elsewhere' => (new SiteForm($this->env, $this->ud, $this->settings, $this->sites))->workerProcessesElsewhere($site->id),
                'max_groups' => WorkerGroup::MAX_PER_SITE,
                'defaults' => WorkerGroup::DEFAULTS,
                'limits' => array_map(static fn (array $r): array => ['min' => $r[0], 'max' => $r[1]], WorkerGroup::NUMBERS),
            ],
        ];
    }

    /** Node.js and npm as a deploy script of this site would find them (before the script changes PATH). */
    private function nodeStatus(Site $site): array
    {
        $admin = Toolchain::configured($this->settings->all());
        try {
            $shims = Toolchain::shims($this->ud->nodeBinDir(), $admin);
        } catch (\Throwable) {
            $shims = null; // the next deployment reports it
        }
        $path = Toolchain::deployPath(Php::binary($this->env, $site->php), $this->ud->home, $shims);
        return Toolchain::node($path, ['PATH' => $path, 'HOME' => $this->ud->home]) + [
            'path' => $path,
            'hint' => Toolchain::hint($this->ud->home),
            'min_major' => Toolchain::MIN_NODE_MAJOR,
            'admin' => [
                'node' => $admin['node'],
                'npm' => $admin['npm'],
                'usable' => $admin['node'] === null || (is_file($admin['node']) && is_executable($admin['node'])),
            ],
        ];
    }

    private function refs(): array
    {
        $site = $this->site($this->req->query('site'));
        $token = $this->creds->tokenFor($site->id);
        if ($token === null) {
            throw new ApiError(400, 'no_token', 'Add a GitHub token under Settings first.');
        }
        $gh = new GitHub($this->env->apiBase(), $token);
        $items = match ($site->environment) {
            'production' => $gh->releases($site->repo),
            // Not narrowed to the branch: that would take one GitHub request per pre-release.
            'staging' => array_values(array_filter($gh->releases($site->repo), static fn (array $t): bool => $t['prerelease'])),
            default => $gh->commits($site->repo, $site->branch),
        };
        $state = State::read($this->ud, $site->id);
        $current = State::entryForRelease($state, (new Releases($site->basePath))->currentId());
        return [
            'site' => $this->siteDto($site),
            'kind' => match ($site->environment) {
                'production' => 'release',
                'staging' => 'prerelease',
                default => 'commit',
            },
            'items' => $items,
            'current_target' => $current['target_id'] ?? null,
        ];
    }

    private function envFile(): array
    {
        $site = $this->site($this->req->query('site'));
        $file = $site->sharedDir() . '/.env';
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        return [
            'site' => $this->siteDto($site),
            'path' => $file,
            'content' => $content,
            'exists' => is_file($file),
            'valid_utf8' => preg_match('//u', $content) === 1,
            'shared' => in_array('.env', $site->sharedPaths, true),
            'live' => Artisan::releaseDir($site) !== null,
            'max_bytes' => self::ENV_MAX,
        ];
    }

    /** A deployment log: the tail without `offset`, what was appended since with it (see tailChunk()). */
    private function log(): array
    {
        $site = $this->site($this->req->query('site'));
        $id = $this->req->query('id');
        $file = $this->ud->logFile($site->id, $id);
        $state = State::read($this->ud, $site->id);
        $entry = null;
        foreach ($state['history'] as $h) {
            if (($h['id'] ?? null) === $id) {
                $entry = $h;
                break;
            }
        }
        return [
            'site' => ['id' => $site->id, 'hostname' => $site->hostname, 'environment' => $site->environment],
            'entry' => $entry,
            'running' => ($state['running']['id'] ?? null) === $id,
        ] + $this->tailChunk($file, $this->req->query('offset'));
    }

    /**
     * The Laravel logs of the live release (storage/logs/*.log; storage is usually a shared
     * path, so this is shared/storage/logs). Read-only. Without `file`, the newest log file;
     * `offset` works as for deployment logs.
     */
    private function appLog(): array
    {
        $site = $this->site($this->req->query('site'));
        $dir = $site->currentPath() . '/storage/logs';
        $real = is_dir($dir) ? realpath($dir) : false;
        $files = $real !== false ? self::logFiles($real) : [];

        $name = $this->req->query('file');
        $chosen = null;
        if ($name !== '') {
            foreach ($files as $f) {
                if ($f['name'] === $name) {
                    $chosen = $f;
                    break;
                }
            }
            if ($chosen === null) {
                throw new ApiError(404, 'no_log_file', 'That log file no longer exists. Laravel may have rotated or removed it.');
            }
            if (!$chosen['readable']) {
                throw new ApiError(403, 'unreadable', "Your account cannot read {$name}. It was probably written by another user, such as the web server; change its owner or permissions over SSH.");
            }
        } else {
            foreach ($files as $f) {
                if ($f['readable']) {
                    $chosen = $f;
                    break;
                }
            }
        }

        $tail = $chosen !== null
            ? $this->tailChunk($real . '/' . $chosen['name'], $this->req->query('offset'))
            : ['chunk' => '', 'offset' => 0, 'more' => false, 'truncated' => false, 'reset' => false, 'size' => 0];
        return [
            'site' => ['id' => $site->id, 'hostname' => $site->hostname, 'environment' => $site->environment],
            'dir' => $real !== false ? $real : $dir,
            'exists' => $real !== false,
            'files' => $files,
            'file' => $chosen['name'] ?? null,
        ] + $tail;
    }

    /** The Artisan page: whether commands can run, the one running and the recent ones. */
    private function commands(): array
    {
        $site = $this->site($this->req->query('site'));
        $this->artisan()->reconcile($site);
        $state = State::read($this->ud, $site->id);
        $dir = Artisan::releaseDir($site);
        return [
            'site' => ['id' => $site->id, 'hostname' => $site->hostname, 'environment' => $site->environment],
            'available' => $dir !== null,
            'cwd' => $dir ?? $site->currentPath(),
            'deploying' => $state['running'] !== null,
            'running' => $state['command_running']['id'] ?? null,
            'history' => array_map(static function (array $c): array {
                unset($c['args']);
                return $c;
            }, $state['commands']),
            'timeout' => $this->settings->int('deploy_timeout'),
            'shortcuts' => Artisan::SHORTCUTS,
            'destructive' => Artisan::DESTRUCTIVE,
            'blocked' => Artisan::BLOCKED,
        ];
    }

    /** The output of an Artisan command; `offset` works as for deployment logs. */
    private function commandLog(): array
    {
        $site = $this->site($this->req->query('site'));
        $id = $this->req->query('id');
        $this->artisan()->reconcile($site);
        $state = State::read($this->ud, $site->id);
        $entry = Artisan::entry($state, $id);
        if ($entry === null) {
            throw ApiError::notFound('This command is no longer in the history.');
        }
        unset($entry['args']);
        return [
            'site' => ['id' => $site->id, 'hostname' => $site->hostname, 'environment' => $site->environment],
            'entry' => $entry,
            'running' => ($state['command_running']['id'] ?? null) === $id,
        ] + $this->tailChunk($this->ud->logFile($site->id, $id), $this->req->query('offset'));
    }

    /** @return list<array{name:string,size:int,modified_at:int,readable:bool}> newest first, at most 100 */
    private static function logFiles(string $dir): array
    {
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            $path = $dir . '/' . $name;
            if (preg_match(self::APP_LOG_PATTERN, $name) !== 1 || !is_file($path)) {
                continue;
            }
            $files[] = [
                'name' => $name,
                'size' => (int) @filesize($path),
                'modified_at' => (int) @filemtime($path),
                'readable' => is_readable($path),
            ];
        }
        usort($files, static fn (array $a, array $b): int => [$b['modified_at'], $a['name']] <=> [$a['modified_at'], $b['name']]);
        return array_slice($files, 0, self::APP_LOG_FILES);
    }

    /**
     * A piece of a growing text file. Without an offset, the last 512 KB (starting at a line
     * boundary); with one, what was appended since (at most 256 KB, cut at a line boundary).
     * An offset past the end (the file was truncated or replaced) starts over.
     *
     * @return array{chunk:string,offset:int,more:bool,truncated:bool,reset:bool,size:int}
     */
    private function tailChunk(string $file, string $offsetParam): array
    {
        clearstatcache(true, $file);
        $size = is_file($file) ? (int) filesize($file) : 0;
        $initial = $offsetParam === '';
        $reset = false;
        if ($initial) {
            $start = max(0, $size - self::LOG_TAIL);
        } else {
            $start = max(0, (int) $offsetParam);
            if ($start > $size) {
                $start = 0;
                $reset = true;
            }
        }
        $len = $initial ? $size - $start : min(self::LOG_CHUNK, $size - $start);
        $chunk = $len > 0 ? (string) file_get_contents($file, false, null, $start, $len) : '';
        $truncated = $initial && $start > 0;
        if ($truncated && ($nl = strpos($chunk, "\n")) !== false) {
            $start += $nl + 1;
            $chunk = substr($chunk, $nl + 1);
        }
        $more = $start + strlen($chunk) < $size;
        if ($more && ($nl = strrpos($chunk, "\n")) !== false) {
            $chunk = substr($chunk, 0, $nl + 1);
        }
        return [
            'chunk' => $chunk,
            'offset' => $start + strlen($chunk),
            'more' => $more,
            'truncated' => $truncated,
            'reset' => $reset,
            'size' => $size,
        ];
    }

    private function settingsData(): array
    {
        $token = $this->creds->defaultToken();
        return [
            'token' => $token !== null ? Credentials::mask($token) : null,
            'has_token' => $token !== null,
            'slack' => $this->slackData(),
            'server' => [
                'poll_interval' => $this->settings->int('poll_interval'),
                'deploy_timeout' => $this->settings->int('deploy_timeout'),
                'max_keep_releases' => $this->settings->int('max_keep_releases'),
            ],
            'php_versions' => $this->phpVersions(),
            'composer' => Php::composer($this->env),
        ];
    }

    // --------------------------------------------------------------- writes

    private function saveSite(array $p): array
    {
        $id = self::str($p, 'site');
        $existing = $id !== '' ? $this->site($id) : null;
        $form = new SiteForm($this->env, $this->ud, $this->settings, $this->sites);
        [$site, $errors] = $form->fromRequest($this->req->withPost($p), $existing);
        // A JSON list, not a form field. Not posted (older clients): keep the current groups.
        if (array_key_exists('workers', $p)) {
            $errors += $form->workers($site, $p['workers']);
        }

        $tokenInput = self::str($p, 'site_token');
        $clearToken = !empty($p['clear_site_token']);
        if ($tokenInput !== '' && !Validate::token($tokenInput)) {
            $errors['site_token'] = 'This does not look like a GitHub token.';
        }
        $webhookInput = trim(self::str($p, 'slack_webhook'));
        if ($webhookInput !== '' && !Validate::slackWebhook($webhookInput)) {
            $errors['slack_webhook'] = self::BAD_WEBHOOK;
        }
        if ($errors !== []) {
            throw ApiError::validation($errors);
        }
        $token = $tokenInput !== ''
            ? $tokenInput
            : ($existing === null || $clearToken ? $this->creds->defaultToken() : $this->creds->tokenFor($existing->id));
        $this->verifyAccess($site->repo, self::branchToCheck($site->environment, $site->branch), $token);

        if ($existing === null) {
            $site->id = $this->sites->newId($site->hostname);
            $site->createdAt = time();
        }
        $this->sites->save($site);
        if ($tokenInput !== '') {
            $this->creds->setSite($site->id, $tokenInput);
        } elseif ($clearToken) {
            $this->creds->setSite($site->id, null);
        }
        if ($webhookInput !== '') {
            $this->creds->setSiteSlackWebhook($site->id, $webhookInput);
            // The address the browser uses; one saved under Settings stays.
            if ($this->creds->panelUrl() === null) {
                $this->creds->setPanelUrl(Validate::panelUrl(self::str($p, 'panel_url')));
            }
        } elseif (!empty($p['clear_slack_webhook'])) {
            $this->creds->setSiteSlackWebhook($site->id, null);
        }
        $sourceChanged = $existing === null
            || $existing->repo !== $site->repo
            || $existing->environment !== $site->environment
            || (!$site->isProduction() && $existing->branch !== $site->branch);
        if ($sourceChanged) {
            State::update($this->ud, $site->id, static function (array $s): array {
                $s['last_poll'] = 0;
                $s['last_handled'] = null;
                $s['remote'] = null;
                $s['etag'] = null;
                return $s;
            });
        }
        $workersChanged = $site->workers !== ($existing->workers ?? []);
        $message = match (true) {
            $existing !== null => 'Site saved.' . ($workersChanged && $this->settings->get('workers_backend') !== 'off' ? ' Queue workers are updated within a minute.' : ''),
            $site->autoDeploy => 'Site created. The first deployment starts within a minute.',
            default => 'Site created. Automatic deployments are off, so deploy it when you are ready.',
        };
        return ['site' => ['id' => $site->id], 'created' => $existing === null, 'message' => $message];
    }

    /** Live check while the user fills in the site form: can the token see the repository (and branch)? */
    private function checkRepo(array $p): array
    {
        $repo = Validate::repo(self::str($p, 'repo'));
        if ($repo === null) {
            throw ApiError::validation(['repo' => 'Use the form owner/repository (or paste the GitHub URL).']);
        }
        $environment = Site::environment(self::str($p, 'environment'));
        // As in SiteForm: an empty branch is main for testing and any branch for staging.
        $branch = self::str($p, 'branch') !== '' || $environment === 'staging' ? self::str($p, 'branch') : 'main';
        if ($environment !== 'production' && $branch !== '' && !Validate::branch($branch)) {
            throw ApiError::validation(['branch' => 'Enter a valid branch name.']);
        }
        $tokenInput = self::str($p, 'site_token');
        if ($tokenInput !== '' && !Validate::token($tokenInput)) {
            throw ApiError::validation(['site_token' => 'This does not look like a GitHub token.']);
        }
        $siteId = self::str($p, 'site');
        $token = $tokenInput !== '' ? $tokenInput : match (true) {
            $siteId !== '' && empty($p['clear_site_token']) && preg_match(UserData::ID_PATTERN, $siteId) === 1 => $this->creds->tokenFor($siteId),
            default => $this->creds->defaultToken(),
        };
        $info = $this->verifyAccess($repo, self::branchToCheck($environment, $branch), $token);
        if ($environment === 'production') {
            $latest = (new GitHub($this->env->apiBase(), $token))->latestRelease($repo)['target'];
            $info['latest_release'] = $latest;
            $message = $latest !== null
                ? "{$info['repo']} is accessible. Latest release: {$latest['label']}."
                : "{$info['repo']} is accessible. It has no published release yet; the first deployment starts when you publish one.";
        } elseif ($environment === 'staging') {
            try {
                $latest = (new GitHub($this->env->apiBase(), $token))->latestPrerelease($repo, $branch)['target'];
            } catch (GitHubException $e) {
                $field = match (true) {
                    $e->getCode() === 401 => 'site_token',
                    str_starts_with($e->getMessage(), 'Branch ') => 'branch',
                    default => 'repo',
                };
                throw ApiError::validation([$field => $e->getMessage()], $e->getMessage());
            }
            $info['latest_release'] = $latest;
            $on = $branch !== '' ? " on {$branch}" : '';
            $message = $latest !== null
                ? "{$info['repo']} is accessible. Latest pre-release{$on}: {$latest['label']}."
                : "{$info['repo']} is accessible. It has no published pre-release{$on} yet; the first deployment starts when you publish one.";
        } else {
            $head = $info['branch_head'];
            $message = "{$info['repo']} is accessible. Branch {$branch} found (latest commit {$head['label']}"
                . ($head['message'] !== '' ? ': ' . gd_trim($head['message'], 60) : '') . ').';
        }
        return ['check' => $info, 'message' => $message];
    }

    private function deleteSite(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        if (strtolower(self::str($p, 'confirm')) !== $site->hostname) {
            throw ApiError::validation(['confirm' => "Type {$site->hostname} to confirm."]);
        }
        $this->artisan()->reconcile($site);
        $state = State::read($this->ud, $site->id);
        if ($state['running'] !== null) {
            throw ApiError::busy('A deployment is running. Try again when it has finished.');
        }
        if ($state['command_running'] !== null) {
            throw ApiError::busy('An Artisan command is running. Stop it or wait for it, then try again.');
        }
        $this->sites->delete($site->id);
        $this->creds->setSite($site->id, null);
        $this->creds->setSiteSlackWebhook($site->id, null);
        foreach ([$this->ud->stateFile($site->id), $this->ud->stateFile($site->id) . '.lock', $this->ud->queueFile($site->id), $this->ud->lockFile($site->id), $this->ud->commandLockFile($site->id)] as $f) {
            @unlink($f);
        }
        Fs::remove($this->ud->logDir($site->id));
        foreach ($site->workers as $g) {
            $log = $this->ud->workerLogFile($site->id, $g['name']);
            @unlink($log);
            @unlink($log . '.1');
        }
        Fs::remove($this->ud->repoDir($site->id));
        return ['message' => "Site {$site->hostname} removed. Its files in {$site->basePath} were left untouched."
            . ($site->workers !== [] && $this->settings->get('workers_backend') !== 'off' ? ' Its queue workers stop within a minute.' : '')];
    }

    private function setAuto(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $site->autoDeploy = array_key_exists('enabled', $p) ? (bool) $p['enabled'] : !$site->autoDeploy;
        $this->sites->save($site);
        return [
            'auto_deploy' => $site->autoDeploy,
            'message' => $site->autoDeploy
                ? "Automatic deployments enabled for {$site->hostname}."
                : "Automatic deployments paused for {$site->hostname}. GitHub is still checked, so you can see when something new is available.",
        ];
    }

    private function deployRef(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $ref = self::str($p, 'ref');
        $ref = $site->followsReleases() ? $ref : strtolower($ref);
        $valid = $site->followsReleases() ? Validate::tag($ref) : Validate::sha($ref);
        if (!$valid) {
            throw ApiError::validation(['ref' => $site->followsReleases() ? 'Enter a valid tag name, for example v1.2.3.' : 'Enter a commit sha (7–40 hexadecimal characters).']);
        }
        return $this->enqueue($site, [
            'action' => 'deploy_ref',
            'ref' => $ref,
            'message' => substr(self::str($p, 'message'), 0, 300),
        ]);
    }

    private function rollback(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $release = self::str($p, 'release');
        $releases = new Releases($site->basePath);
        if (preg_match(Releases::ID_PATTERN, $release) !== 1 || !is_dir($releases->path($release))) {
            throw ApiError::notFound('That release no longer exists.');
        }
        if ($releases->currentId() === $release) {
            throw ApiError::busy("Release {$release} is already live.");
        }
        return $this->enqueue($site, ['action' => 'rollback', 'release' => $release]);
    }

    private function enqueue(Site $site, array $request): array
    {
        $file = $this->ud->queueFile($site->id);
        if (is_file($file)) {
            throw ApiError::busy('Another action is already waiting to start. Wait for it, or cancel it first.');
        }
        $request += ['requested_at' => time()];
        Store::write($file, $request);
        $what = $request['action'] === 'rollback' ? 'Rollback' : 'Deployment';
        return ['queued' => $request, 'message' => "{$what} queued. It starts within a minute."];
    }

    private function cancelQueue(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $file = $this->ud->queueFile($site->id);
        if (!is_file($file)) {
            return ['cancelled' => false, 'message' => 'Nothing was waiting anymore; the action may have started already.'];
        }
        @unlink($file);
        return ['cancelled' => true, 'message' => 'Queued action cancelled.'];
    }

    private function checkDocroot(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $result = Docroot::check($site);
        State::update($this->ud, $site->id, static function (array $s) use ($result): array {
            $s['docroot'] = $result;
            return $s;
        });
        return ['docroot' => $result, 'message' => $result['message']];
    }

    private function saveEnv(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $raw = $p['content'] ?? null;
        if (!is_string($raw)) {
            throw ApiError::validation(['content' => 'Nothing to save.']);
        }
        $content = str_replace(["\r\n", "\r"], "\n", $raw);
        if (strlen($content) > self::ENV_MAX) {
            throw ApiError::validation(['content' => 'The file is too large (max 64 KB).']);
        }
        Fs::ensureDir($site->sharedDir(), 0755);
        Fs::writeAtomic($site->sharedDir() . '/.env', $content, 0640);
        return [
            'bytes' => strlen($content),
            'message' => 'Saved. Refresh the config cache (php artisan optimize) or deploy again for the changes to take effect.',
        ];
    }

    private function runCommand(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        $entry = $this->artisan()->start($site, self::str($p, 'command'), self::str($p, 'confirm'));
        unset($entry['args']);
        return ['command' => $entry, 'message' => "Started {$entry['command']}."];
    }

    private function stopCommand(array $p): array
    {
        $site = $this->site(self::str($p, 'site'));
        return ['message' => $this->artisan()->stop($site, self::str($p, 'id'))];
    }

    private function artisan(): Artisan
    {
        return new Artisan($this->env, $this->ud, $this->settings);
    }

    private function saveToken(array $p): array
    {
        $token = self::str($p, 'token');
        if (!Validate::token($token)) {
            throw ApiError::validation(['token' => 'This does not look like a GitHub token.']);
        }
        try {
            $r = (new GitHub($this->env->apiBase(), $token))->get('/rate_limit');
            if ($r['status'] !== 200) {
                throw new GitHubException('GitHub did not accept the token.');
            }
        } catch (GitHubException $e) {
            throw ApiError::validation(['token' => $e->getMessage()], $e->getMessage());
        }
        $this->creds->setDefault($token);
        return ['token' => Credentials::mask($token), 'has_token' => true, 'message' => 'GitHub token saved. GitHub accepted it.'];
    }

    private function removeToken(): array
    {
        $this->creds->setDefault(null);
        return ['token' => null, 'has_token' => false, 'message' => 'GitHub token removed.'];
    }

    /** @return array{webhook:?string, panel_url:?string} */
    private function slackData(): array
    {
        $webhook = $this->creds->slackWebhook();
        return ['webhook' => $webhook !== null ? Slack::mask($webhook) : null, 'panel_url' => $this->creds->panelUrl()];
    }

    /** The global webhook (empty keeps the saved one) and the DirectAdmin address (empty: no links). */
    private function saveSlack(array $p): array
    {
        $errors = [];
        $webhook = trim(self::str($p, 'webhook'));
        if ($webhook !== '' && !Validate::slackWebhook($webhook)) {
            $errors['webhook'] = self::BAD_WEBHOOK;
        }
        $panelInput = trim(self::str($p, 'panel_url'));
        $panel = Validate::panelUrl($panelInput);
        if ($panelInput !== '' && $panel === null) {
            $errors['panel_url'] = 'Use only the address and port, such as https://server.example.com:2222.';
        }
        if ($errors !== []) {
            throw ApiError::validation($errors);
        }
        if ($webhook !== '') {
            $this->creds->setSlackWebhook($webhook);
        }
        $this->creds->setPanelUrl($panel);
        return ['slack' => $this->slackData(), 'message' => 'Slack settings saved.'];
    }

    private function removeSlack(): array
    {
        $this->creds->setSlackWebhook(null);
        return ['slack' => $this->slackData(), 'message' => 'Slack webhook removed.'];
    }

    private function testSlack(): array
    {
        $webhook = $this->creds->slackWebhook();
        if ($webhook === null) {
            throw new ApiError(400, 'no_webhook', 'Save a Slack webhook first.');
        }
        $error = (new Slack($this->env, $this->ud))->send($webhook, Slack::testMessage($this->ud->user));
        if ($error !== null) {
            throw new ApiError(400, 'slack_failed', $error);
        }
        return ['message' => 'Test message sent. Check the Slack channel.'];
    }

    // -------------------------------------------------------------- helpers

    private function site(string $id): Site
    {
        $site = preg_match(UserData::ID_PATTERN, $id) === 1 ? $this->sites->get($id) : null;
        if ($site === null) {
            throw ApiError::notFound('This site does not exist (anymore).');
        }
        return $site;
    }

    /** The branch the site form checks on GitHub: testing's branch, staging's if one is set. */
    private static function branchToCheck(string $environment, string $branch): ?string
    {
        return $environment === 'production' || $branch === '' ? null : $branch;
    }

    /**
     * Checks that $token can read the repository and, unless $branch is null, the branch.
     * Failures become field errors for the site form.
     */
    private function verifyAccess(string $repo, ?string $branch, ?string $token): array
    {
        if ($token === null) {
            throw ApiError::validation(['site_token' => 'Add a GitHub token under Settings, or enter one for this site.'], 'There is no GitHub token to check the repository with.');
        }
        try {
            $gh = new GitHub($this->env->apiBase(), $token);
            $info = $gh->repository($repo);
            $head = $branch !== null ? $gh->branchHead($repo, $branch)['target'] : null;
        } catch (GitHubException $e) {
            $field = match (true) {
                $e->getCode() === 401 => 'site_token',
                $branch !== null && str_starts_with($e->getMessage(), 'Branch ') => 'branch',
                default => 'repo',
            };
            throw ApiError::validation([$field => $e->getMessage()], $e->getMessage());
        }
        return [
            'repo' => (string) ($info['full_name'] ?? $repo),
            'private' => (bool) ($info['private'] ?? false),
            'default_branch' => isset($info['default_branch']) ? (string) $info['default_branch'] : null,
            'branch_head' => $head,
        ];
    }

    /** Everything the list and detail pages show about a site. */
    private function status(Site $site, ?array $state = null): array
    {
        $state ??= State::read($this->ud, $site->id);
        $currentId = (new Releases($site->basePath))->currentId();
        $current = State::entryForRelease($state, $currentId);
        $remote = is_array($state['remote']) ? $state['remote'] : null;
        $queued = Store::read($this->ud->queueFile($site->id), []);
        return [
            'site' => $this->siteDto($site),
            'current_id' => $currentId,
            'current' => $current,
            'last' => $state['history'][0] ?? null,
            'remote' => $remote,
            'queued' => $queued !== [] ? $queued : null,
            'running' => $state['running'],
            // An Artisan command that holds back queued actions (see Runner::processSite()).
            'command' => $state['command_running'] !== null ? [
                'id' => (string) $state['command_running']['id'],
                'command' => (string) (Artisan::entry($state, (string) $state['command_running']['id'])['command'] ?? 'php artisan'),
            ] : null,
            'update_available' => $remote !== null && ($current['target_id'] ?? null) !== $remote['id'],
            'docroot' => $state['docroot'],
            'last_poll' => $state['last_poll'] ?: null,
            'poll_error' => $state['poll_error'],
        ];
    }

    private function siteDto(Site $site, bool $withScript = false): array
    {
        $a = $site->toArray();
        if (!$withScript) {
            unset($a['script']);
        }
        return $a + [
            'source_label' => $site->sourceLabel(),
            'docroot_path' => $site->docrootPath(),
            'current_path' => $site->currentPath(),
        ];
    }

    /** @return list<array{key:string,label:string}> */
    private function phpVersions(): array
    {
        return array_map(
            static fn (string $k): array => ['key' => $k, 'label' => Php::label($k)],
            array_map('strval', array_keys(Php::versions($this->env))),
        );
    }
}
