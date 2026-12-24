<?php

declare(strict_types=1);

namespace GitDeploy;

/** Builds and validates a Site from the edit form. */
final class SiteForm
{
    public const MAX_SHARED = 20;

    public function __construct(
        private Env $env,
        private UserData $ud,
        private Settings $settings,
        private Sites $sites,
    ) {
    }

    /** @return array{0:Site,1:array<string,string>} */
    public function fromRequest(Request $req, ?Site $existing): array
    {
        $site = $existing !== null ? clone $existing : new Site();
        $errors = [];
        $domains = Domains::forHome($this->ud->home);

        $host = strtolower(trim($req->input('hostname')));
        $site->hostname = $host;
        if (!Validate::hostname($host)) {
            $errors['hostname'] = 'Enter a valid domain name, for example test.example.com.';
        } elseif (Domains::owner($host, $domains) === null) {
            $errors['hostname'] = 'This is not one of your domains or a subdomain of one.';
        }

        $site->environment = Site::environment($req->input('environment'));

        $repoInput = trim($req->input('repo'));
        $repo = Validate::repo($repoInput);
        $site->repo = $repo ?? $repoInput;
        if ($repo === null) {
            $errors['repo'] = 'Use the form owner/repository (or paste the GitHub URL).';
        }

        // Staging: the branch only narrows which pre-releases are deployed; empty means any branch.
        $branch = trim($req->input('branch'));
        $site->branch = $branch !== '' || $site->isStaging() ? $branch : 'main';
        if (!$site->isProduction() && $site->branch !== '' && !Validate::branch($site->branch)) {
            $errors['branch'] = 'Enter a valid branch name.';
        }

        $site->autoDeploy = $req->checkbox('auto_deploy');

        $php = $req->input('php', 'default');
        if (!isset(Php::versions($this->env)[$php])) {
            $errors['php'] = 'Choose an installed PHP version.';
        } else {
            $site->php = $php;
        }

        // Not posted (older API clients): keep the current setting.
        if ($req->has('app_dir')) {
            $app = trim($req->input('app_dir'), " \t/");
            $site->appDir = $app === '.' ? '' : $app;
            if ($site->appDir !== '' && (!Fs::isSafeRelative($site->appDir) || $site->appDir === '.git' || str_starts_with($site->appDir, '.git/'))) {
                $errors['app_dir'] = 'Use a folder inside the repository, such as website, or leave it empty for the repository root.';
            }
        }

        $web = trim($req->input('web_dir'), " \t/");
        $site->webDir = $web === '' ? '.' : $web;
        if ($site->webDir !== '.' && !Fs::isSafeRelative($site->webDir)) {
            $errors['web_dir'] = $site->appDir !== ''
                ? "Use a relative path inside {$site->appDir}/, such as public."
                : 'Use a relative path inside the repository, such as public.';
        }

        $shared = [];
        foreach (preg_split('/[\r\n,]+/', $req->text('shared_paths')) ?: [] as $line) {
            $p = trim(trim($line), '/');
            if ($p === '') {
                continue;
            }
            if (!Fs::isSafeRelative($p) || $p === '.git' || str_starts_with($p, '.git/')) {
                $errors['shared_paths'] = "Invalid shared path: {$p}";
                continue;
            }
            $shared[$p] = true;
        }
        $site->sharedPaths = array_keys($shared);
        if (count($site->sharedPaths) > self::MAX_SHARED) {
            $errors['shared_paths'] = 'At most ' . self::MAX_SHARED . ' shared paths.';
        }

        // Not posted (older API clients): keep the current setting.
        if ($req->has('shared_dir')) {
            $dir = trim($req->input('shared_dir'), " \t/");
            $site->sharedDirName = $dir;
            if (!Validate::sharedDir($dir)) {
                $errors['shared_dir'] = 'Use a single folder name such as shared, or leave it empty for the base path. '
                    . 'Not allowed: ' . implode(', ', Site::RESERVED_NAMES) . '.';
            }
        }
        if ($site->sharedDirName === '' && !isset($errors['shared_paths'])) {
            foreach ($site->sharedPaths as $p) {
                if (in_array(explode('/', $p)[0], Site::RESERVED_NAMES, true)) {
                    $errors['shared_paths'] = "{$p} cannot be a shared path without a shared directory: it would be <base>/{$p}.";
                    break;
                }
            }
        }

        // Not posted (older API clients): keep the current setting.
        if ($req->has('slack_notify')) {
            $notify = $req->input('slack_notify');
            if (in_array($notify, Site::SLACK_NOTIFY, true)) {
                $site->slackNotify = $notify;
            } else {
                $errors['slack_notify'] = 'Choose which results to send to Slack.';
            }
        }

        $max = $this->settings->int('max_keep_releases');
        $keep = $req->input('keep_releases');
        $site->keepReleases = is_numeric($keep) ? (int) $keep : $this->settings->int('keep_releases');
        if ($site->keepReleases < 1 || $site->keepReleases > $max) {
            $errors['keep_releases'] = "Choose a number between 1 and {$max}.";
        }

        $site->basePath = $this->basePath($req->input('base_path'), $host, $domains, $site, $existing?->id, $errors);

        // The live release links to the shared paths where they are now; moving them is up to the user.
        if (
            $existing !== null && !isset($errors['shared_dir'])
            && $site->sharedDirName !== $existing->sharedDirName
            && (new Releases($site->basePath))->currentId() !== null
        ) {
            $errors['shared_dir'] = "This site is deployed with its shared paths in {$existing->sharedDir()}, so the shared directory can no longer be changed.";
        }

        $script = ScriptBuilder::normalize($req->text('script'));
        $site->script = trim($script) === '' ? ScriptBuilder::defaultScript($this->env) : $script;
        $scriptErrors = ScriptBuilder::validate($site->script);
        if ($scriptErrors !== []) {
            $errors['script'] = implode(' ', $scriptErrors);
        }

        return [$site, $errors];
    }

    /**
     * Queue worker groups from the form, as a JSON list (posted outside the form fields, which
     * are plain strings). Errors use keys like workers.0.queues; `workers` for the whole list.
     *
     * @return array<string,string> errors
     */
    public function workers(Site $site, mixed $raw): array
    {
        $errors = [];
        $groups = [];
        $names = [];
        $list = is_array($raw) ? array_values($raw) : [];
        if (count($list) > WorkerGroup::MAX_PER_SITE) {
            $errors['workers'] = 'At most ' . WorkerGroup::MAX_PER_SITE . ' worker groups per site.';
        }
        foreach (array_slice($list, 0, WorkerGroup::MAX_PER_SITE) as $i => $item) {
            [$g, $groupErrors] = WorkerGroup::validate($item);
            if (!isset($groupErrors['name']) && isset($names[$g['name']])) {
                $groupErrors['name'] = 'Another group of this site has this name.';
            }
            $names[$g['name']] = true;
            foreach ($groupErrors as $field => $message) {
                $errors["workers.{$i}.{$field}"] = $message;
            }
            $groups[] = $g;
        }
        $site->workers = $groups;

        $max = $this->settings->int('max_worker_processes');
        $used = $this->workerProcessesElsewhere($site->id);
        $mine = WorkerGroup::processes($groups);
        if (!isset($errors['workers']) && $mine > 0 && $used + $mine > $max) {
            $errors['workers'] = $max === 0
                ? 'The administrator does not allow queue workers for your account.'
                : "Your account may run {$max} worker processes in all" . ($used > 0 ? ", and your other sites use {$used}" : '') . '.';
        }
        return $errors;
    }

    /** Worker processes of the user's enabled groups on other sites than $siteId. */
    public function workerProcessesElsewhere(string $siteId): int
    {
        $n = 0;
        foreach ($this->sites->all() as $other) {
            if ($other->id !== $siteId) {
                $n += WorkerGroup::processes($other->workers);
            }
        }
        return $n;
    }

    private function basePath(string $input, string $host, array $domains, Site $site, ?string $selfId, array &$errors): string
    {
        $home = rtrim($this->ud->home, '/');
        $input = trim($input);
        if ($input === '') {
            $default = Validate::hostname($host) ? Domains::defaultBase($home, $host, $domains) : null;
            if ($default === null) {
                return '';
            }
            $input = $default;
        } elseif (str_starts_with($input, '~/')) {
            $input = $home . substr($input, 1);
        } elseif ($input[0] !== '/') {
            $input = $home . '/' . $input;
        }

        $path = Fs::normalize($input);
        if ($path === null) {
            $errors['base_path'] = 'Use a path inside your home directory, without "..".';
            return $input;
        }
        $realHome = realpath($home) ?: $home;
        $realAncestor = Fs::realAncestor($path);
        if ($path === $home || !Fs::isWithin($path, $home) || $realAncestor === null || !Fs::isWithin($realAncestor, $realHome)) {
            $errors['base_path'] = 'The path must be inside your home directory.';
        } elseif (Fs::isWithin($path, $this->ud->dir) || $path === $home . '/domains') {
            $errors['base_path'] = 'Choose a dedicated directory for this site.';
        } elseif (preg_match('~/(public_html|private_html)(/|$)~', substr($path, strlen($home))) === 1) {
            $errors['base_path'] = 'The base path must not be inside public_html or private_html: shared files such as .env would become public.';
        } else {
            $self = clone $site;
            $self->basePath = $path;
            foreach ($this->sites->all() as $other) {
                if ($other->id === $selfId || $other->basePath === '') {
                    continue;
                }
                // Nesting is fine (testing app in ~/domains/x/apps/test next to production in
                // ~/domains/x), but a base may not be shared or live inside another site's
                // releases/, shared directory (or shared paths) or current.
                if ($path === $other->basePath || self::insideReserved($path, $other) || self::insideReserved($other->basePath, $self)) {
                    $errors['base_path'] = "This path conflicts with the site {$other->hostname} ({$other->basePath}).";
                    break;
                }
            }
        }
        return $path;
    }

    private static function insideReserved(string $path, Site $site): bool
    {
        foreach ($site->reservedPaths() as $reserved) {
            if (Fs::isWithin($path, $reserved)) {
                return true;
            }
        }
        return false;
    }
}
