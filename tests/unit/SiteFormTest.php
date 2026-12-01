<?php

declare(strict_types=1);

namespace GitDeploy\Tests;

use GitDeploy\Domains;
use GitDeploy\Env;
use GitDeploy\Request;
use GitDeploy\Settings;
use GitDeploy\Site;
use GitDeploy\SiteForm;
use GitDeploy\Sites;
use GitDeploy\UserData;

final class SiteFormTest extends TestCase
{
    private UserData $ud;
    private Sites $sites;

    protected function setUp(): void
    {
        parent::setUp();
        $home = $this->tmp . '/home';
        mkdir($home . '/domains/example.com/public_html', 0755, true);
        mkdir($home . '/domains/other.org', 0755, true);
        $this->ud = new UserData('alice', $home, '/bin/bash');
        $this->ud->ensure();
        $this->sites = new Sites($this->ud);
    }

    private function submit(array $post, ?Site $existing = null): array
    {
        $post += [
            'hostname' => 'example.com',
            'environment' => 'testing',
            'repo' => 'acme/app',
            'branch' => 'main',
            'auto_deploy' => '1',
            'php' => 'default',
            'web_dir' => 'public',
            'shared_paths' => ".env\nstorage",
            'keep_releases' => '5',
            'base_path' => '',
            'script' => '',
        ];
        $env = Env::detect();
        return (new SiteForm($env, $this->ud, Settings::load($env), $this->sites))->fromRequest(Request::fake([], $post), $existing);
    }

    public function testDefaultsForDomainAndSubdomain(): void
    {
        [$site, $errors] = $this->submit([]);
        self::assertSame([], $errors);
        self::assertSame($this->ud->home . '/domains/example.com', $site->basePath);
        self::assertSame($this->ud->home . '/domains/example.com/current/public', $site->docrootPath());
        self::assertStringContainsString('$CREATE_RELEASE()', $site->script);

        [$sub, $errors] = $this->submit(['hostname' => 'test.example.com']);
        self::assertSame([], $errors);
        self::assertSame($this->ud->home . '/domains/example.com/apps/test', $sub->basePath);
    }

    public function testRejectsForeignHostsAndBadPaths(): void
    {
        self::assertArrayHasKey('hostname', $this->submit(['hostname' => 'someone-else.net'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['base_path' => '/etc/app'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['base_path' => '~/../bob/app'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['base_path' => '~/domains/example.com/public_html/app'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['base_path' => '~/.laravel-github-deploy/x'])[1]);
        self::assertArrayHasKey('web_dir', $this->submit(['web_dir' => '../secret'])[1]);
        self::assertArrayHasKey('shared_paths', $this->submit(['shared_paths' => "../../etc"])[1]);
        self::assertArrayHasKey('branch', $this->submit(['branch' => '--upload-pack=x'])[1]);
        self::assertArrayHasKey('repo', $this->submit(['repo' => 'not a repo'])[1]);
        self::assertArrayHasKey('script', $this->submit(['script' => 'echo no macros'])[1]);
        self::assertArrayHasKey('keep_releases', $this->submit(['keep_releases' => '0'])[1]);
    }

    public function testApplicationDirectory(): void
    {
        [$site, $errors] = $this->submit([]);
        self::assertSame([], $errors);
        self::assertSame('', $site->appDir, 'not posted: the repository root');

        [$site, $errors] = $this->submit(['app_dir' => ' /website/ ']);
        self::assertSame([], $errors);
        self::assertSame('website', $site->appDir);
        self::assertSame($this->ud->home . '/domains/example.com/current/public', $site->docrootPath(), 'the web directory is relative to the release');
        self::assertSame('website', Site::fromArray($site->toArray())->appDir, 'saved and loaded');

        self::assertSame('apps/web', $this->submit(['app_dir' => 'apps/web'])[0]->appDir);
        self::assertSame('', $this->submit(['app_dir' => '.'])[0]->appDir);
        self::assertSame('', $this->submit(['app_dir' => ''])[0]->appDir);

        foreach (['../website', 'web/../..', '.git', '.git/hooks', 'a b'] as $bad) {
            self::assertArrayHasKey('app_dir', $this->submit(['app_dir' => $bad])[1], $bad);
        }

        // Older API clients do not post the field: the saved setting stays.
        $existing = Site::fromArray(['app_dir' => 'website']);
        self::assertSame('website', $this->submit([], $existing)[0]->appDir);
        self::assertSame('', $this->submit(['app_dir' => ''], $existing)[0]->appDir);
    }

    public function testSitesSavedBeforeTheApplicationDirectoryDeployTheRepositoryRoot(): void
    {
        self::assertSame('', Site::fromArray(['web_dir' => 'public'])->appDir);
        self::assertSame('', Site::fromArray(['app_dir' => '../etc'])->appDir, 'an unsafe stored value is ignored');
    }

    public function testEnvironmentsAndBranch(): void
    {
        // Testing: an empty branch means main.
        [$site, $errors] = $this->submit(['branch' => '']);
        self::assertSame([], $errors);
        self::assertSame('main', $site->branch);
        self::assertSame('branch main', $site->sourceLabel());

        // Staging: an empty branch means pre-releases from any branch.
        [$site, $errors] = $this->submit(['environment' => 'staging', 'branch' => '']);
        self::assertSame([], $errors);
        self::assertSame('staging', $site->environment);
        self::assertSame('', $site->branch);
        self::assertTrue($site->followsReleases());
        self::assertSame('latest pre-release', $site->sourceLabel());

        [$site, $errors] = $this->submit(['environment' => 'staging', 'branch' => 'dev']);
        self::assertSame([], $errors);
        self::assertSame('latest pre-release on dev', $site->sourceLabel());
        self::assertArrayHasKey('branch', $this->submit(['environment' => 'staging', 'branch' => '--upload-pack=x'])[1]);

        // Production ignores the branch; unknown environments become testing.
        self::assertSame([], $this->submit(['environment' => 'production', 'branch' => '--x'])[1]);
        self::assertSame('testing', $this->submit(['environment' => 'qa'])[0]->environment);
    }

    public function testSiteEnvironmentRoundTrip(): void
    {
        $site = Site::fromArray(['environment' => 'staging', 'branch' => '']);
        self::assertSame('staging', $site->environment);
        self::assertSame('', $site->branch);
        self::assertSame('staging', Site::fromArray($site->toArray())->environment);
        self::assertSame('testing', Site::fromArray(['environment' => 'acceptance'])->environment);
        self::assertSame('testing', Site::fromArray([])->environment);
    }

    public function testRejectsBasePathEscapingHomeThroughSymlink(): void
    {
        symlink('/tmp', $this->ud->home . '/escape');
        self::assertArrayHasKey('base_path', $this->submit(['base_path' => '~/escape/app'])[1]);
    }

    public function testRejectsOverlappingSites(): void
    {
        [$site] = $this->submit([]);
        $site->id = 'example-com';
        $this->sites->save($site);
        // Production on example.com + testing on test.example.com (default bases) is the common setup.
        [, $errors] = $this->submit(['hostname' => 'test.example.com']);
        self::assertSame([], $errors);
        [, $errors] = $this->submit(['hostname' => 'other.org']);
        self::assertSame([], $errors);
        // Same base, or a base inside another site's releases/shared/current, is refused.
        self::assertArrayHasKey('base_path', $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com/shared/x'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com/current'])[1]);
        // Editing the same site does not conflict with itself.
        [, $errors] = $this->submit([], $site);
        self::assertSame([], $errors);
    }

    public function testSharedDirectory(): void
    {
        $base = $this->ud->home . '/domains/example.com';

        // Not posted: the default (or the existing site's value) is kept.
        [$site, $errors] = $this->submit([]);
        self::assertSame([], $errors);
        self::assertSame('shared', $site->sharedDirName);
        self::assertSame($base . '/shared', $site->sharedDir());

        [$site, $errors] = $this->submit(['shared_dir' => '']);
        self::assertSame([], $errors);
        self::assertSame('', $site->sharedDirName);
        self::assertSame($base, $site->sharedDir());
        self::assertSame('', $this->submit([], $site)[0]->sharedDirName);

        [$site, $errors] = $this->submit(['shared_dir' => ' /data/ ']);
        self::assertSame([], $errors);
        self::assertSame($base . '/data', $site->sharedDir());

        foreach (['releases', 'current', 'public_html', 'a/b', '..', 'x y'] as $bad) {
            self::assertArrayHasKey('shared_dir', $this->submit(['shared_dir' => $bad])[1], $bad);
        }

        // Without a shared directory, shared paths sit in the base path and may not take its reserved names.
        self::assertArrayHasKey('shared_paths', $this->submit(['shared_dir' => '', 'shared_paths' => ".env\ncurrent/x"])[1]);
        self::assertArrayHasKey('shared_paths', $this->submit(['shared_dir' => '', 'shared_paths' => 'public_html'])[1]);
        self::assertSame([], $this->submit(['shared_dir' => 'data', 'shared_paths' => 'current/x'])[1]);
    }

    public function testSharedDirectoryRoundTrip(): void
    {
        self::assertSame('shared', Site::fromArray([])->sharedDirName);
        self::assertSame('', Site::fromArray(['shared_dir' => ''])->sharedDirName);
        self::assertSame('shared', Site::fromArray(['shared_dir' => '../x'])->sharedDirName);
        $site = Site::fromArray(['shared_dir' => 'data']);
        self::assertSame('data', Site::fromArray($site->toArray())->sharedDirName);
    }

    public function testSharedDirectoryLockedOnceDeployed(): void
    {
        [$site] = $this->submit([]);
        $site->id = 'example-com';
        $this->sites->save($site);

        // Not deployed yet: it can still change.
        self::assertSame([], $this->submit(['shared_dir' => ''], $site)[1]);

        mkdir($site->basePath . '/releases/2611241430', 0755, true);
        symlink('releases/2611241430', $site->basePath . '/current');
        self::assertArrayHasKey('shared_dir', $this->submit(['shared_dir' => ''], $site)[1]);
        self::assertArrayHasKey('shared_dir', $this->submit(['shared_dir' => 'data'], $site)[1]);
        self::assertSame([], $this->submit(['shared_dir' => 'shared'], $site)[1]);
        self::assertSame([], $this->submit([], $site)[1]);
        // A new base path starts a fresh layout.
        self::assertSame([], $this->submit(['shared_dir' => '', 'base_path' => '~/domains/example.com/app2'], $site)[1]);
    }

    public function testOverlapFollowsSharedDirectory(): void
    {
        [$site] = $this->submit(['shared_dir' => '']);
        $site->id = 'example-com';
        $this->sites->save($site);
        // Without a shared directory, the other site's shared paths are reserved and shared/ is not.
        self::assertArrayHasKey('base_path', $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com/storage/x'])[1]);
        self::assertSame([], $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com/shared/x'])[1]);
        self::assertArrayHasKey('base_path', $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com/releases/x'])[1]);

        // The reverse: shared paths (or a shared directory) that would contain another site's base path.
        [$nested] = $this->submit(['hostname' => 'test.example.com', 'base_path' => '~/domains/example.com/apps/test']);
        $nested->id = 'test-example-com';
        $this->sites->save($nested);
        self::assertArrayHasKey('base_path', $this->submit(['shared_dir' => '', 'shared_paths' => 'apps'], $site)[1]);
        self::assertArrayHasKey('base_path', $this->submit(['shared_dir' => 'apps'], $site)[1]);
    }

    public function testDomainHelpers(): void
    {
        $domains = ['example.com', 'shop.example.com'];
        self::assertSame('shop.example.com', Domains::owner('a.shop.example.com', $domains));
        self::assertNull(Domains::owner('example.org', $domains));
        self::assertSame('/h/domains/shop.example.com/apps/a', Domains::defaultBase('/h', 'a.shop.example.com', $domains));
    }
}
