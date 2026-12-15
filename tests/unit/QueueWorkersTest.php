<?php

declare(strict_types=1);

namespace GitDeploy\Tests;

use GitDeploy\Env;
use GitDeploy\QueueWorkers;
use GitDeploy\Settings;
use GitDeploy\Site;
use GitDeploy\SiteForm;
use GitDeploy\Sites;
use GitDeploy\Store;
use GitDeploy\SupervisorBackend;
use GitDeploy\SystemdBackend;
use GitDeploy\UserData;
use GitDeploy\WorkerGroup;
use PHPUnit\Framework\Attributes\DataProvider;

final class QueueWorkersTest extends TestCase
{
    private string $home;
    private string $user;
    private array $pw;
    private string $ctlLog;
    private UserData $ud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = $this->tmp . '/home';
        $this->pw = posix_getpwuid(posix_geteuid());
        $this->user = (string) $this->pw['name'];
        $this->ctlLog = $this->tmp . '/ctl.log';
        mkdir($this->home . '/domains/example.com/current', 0755, true);
        touch($this->home . '/domains/example.com/current/artisan');
        mkdir($this->tmp . '/systemd', 0755);
        mkdir($this->tmp . '/supervisor', 0755);
        putenv('GIT_DEPLOY_HOME=' . $this->home);
        putenv('GIT_DEPLOY_PHP_BIN=' . PHP_BINARY);
        putenv('GIT_DEPLOY_PHP_DIR_GLOB=' . $this->tmp . '/no-php');
        putenv('GIT_DEPLOY_SYSTEMD_DIR=' . $this->tmp . '/systemd');
        putenv('GIT_DEPLOY_SUPERVISOR_DIR=' . $this->tmp . '/supervisor');
        putenv('GIT_DEPLOY_WORKERS_CTL_LOG=' . $this->ctlLog);
        $this->ud = new UserData($this->user, $this->home, '/bin/bash');
        $this->ud->ensure();
    }

    protected function tearDown(): void
    {
        foreach (['GIT_DEPLOY_HOME', 'GIT_DEPLOY_PHP_BIN', 'GIT_DEPLOY_PHP_DIR_GLOB', 'GIT_DEPLOY_SYSTEMD_DIR', 'GIT_DEPLOY_SUPERVISOR_DIR', 'GIT_DEPLOY_WORKERS_CTL_LOG'] as $v) {
            putenv($v);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------ WorkerGroup

    public function testGroupDefaultsAndArguments(): void
    {
        [$g, $errors] = WorkerGroup::validate(['name' => 'Default', 'queues' => 'high, default high', 'connection' => 'redis', 'processes' => '2']);
        self::assertSame([], $errors);
        self::assertSame('default', $g['name']);
        self::assertSame('high,default', $g['queues']);
        self::assertSame(2, $g['processes']);
        self::assertSame(
            ['redis', '--queue=high,default', '--tries=3', '--timeout=60', '--sleep=3', '--max-time=3600', '--memory=128', '--backoff=0'],
            WorkerGroup::arguments($g),
        );
        self::assertSame(90, WorkerGroup::stopWait($g));
    }

    /** @return iterable<string,array{array,string}> */
    public static function badGroups(): iterable
    {
        yield 'newline in queue' => [['name' => 'a', 'queues' => "default\nExecStartPre=/bin/evil"], 'queues'];
        yield 'specifier' => [['name' => 'a', 'queues' => 'a%h'], 'queues'];
        yield 'variable' => [['name' => 'a', 'connection' => '$HOME'], 'connection'];
        yield 'semicolon' => [['name' => 'a', 'connection' => 'redis;x'], 'connection'];
        yield 'quote' => [['name' => 'a', 'queues' => "it's"], 'queues'];
        yield 'space in name' => [['name' => 'a b'], 'name'];
        yield 'option as connection' => [['name' => 'a', 'connection' => '--env=x'], 'connection'];
        yield 'too many processes' => [['name' => 'a', 'processes' => 33], 'processes'];
        yield 'fraction' => [['name' => 'a', 'tries' => '1.5'], 'tries'];
        yield 'negative' => [['name' => 'a', 'sleep' => -1], 'sleep'];
        yield 'memory too low' => [['name' => 'a', 'memory' => 8], 'memory'];
    }

    #[DataProvider('badGroups')]
    public function testInvalidGroupsAreRefused(array $raw, string $field): void
    {
        [, $errors] = WorkerGroup::validate($raw);
        self::assertArrayHasKey($field, $errors);
        self::assertNull(WorkerGroup::clean($raw));
    }

    public function testCleanListDropsInvalidAndDuplicateGroups(): void
    {
        $list = WorkerGroup::cleanList([['name' => 'a'], ['name' => 'a', 'processes' => 2], ['name' => 'b;'], ['name' => 'c']]);
        self::assertSame(['a', 'c'], array_column($list, 'name'));
        self::assertSame(1, $list[0]['processes']);
    }

    public function testSiteWithoutWorkersKeyLoads(): void
    {
        $site = Site::fromArray(['id' => 'x', 'hostname' => 'x.example.com']);
        self::assertSame([], $site->workers);
        $site->workers = [WorkerGroup::DEFAULTS];
        self::assertSame($site->workers, Site::fromArray($site->toArray())->workers);
    }

    public function testSiteFormChecksGroupsAndTheAccountLimit(): void
    {
        $env = Env::detect();
        $settings = $this->saveSettings('systemd', 3);
        $other = new Site();
        $other->id = 'other';
        $other->hostname = 'other.example.com';
        $other->workers = WorkerGroup::cleanList([['name' => 'default', 'processes' => 2]]);
        (new Sites($this->ud))->save($other);
        $form = new SiteForm($env, $this->ud, $settings, new Sites($this->ud));

        $site = new Site();
        $site->id = 'example-com';
        self::assertSame([], $form->workers($site, [['name' => 'default', 'processes' => 1]]));
        self::assertSame(1, $site->workers[0]['processes']);

        $errors = $form->workers($site, [['name' => 'default', 'processes' => 2]]);
        self::assertSame('Your account may run 3 worker processes in all, and your other sites use 2.', $errors['workers']);
        self::assertSame([], $form->workers($site, [['name' => 'default', 'processes' => 2, 'enabled' => false]]), 'groups that are off do not count');

        $errors = $form->workers($site, [['name' => 'a'], ['name' => 'a', 'queues' => 'x y;']]);
        self::assertArrayHasKey('workers.1.name', $errors);
        self::assertArrayHasKey('workers.1.queues', $errors);
    }

    public function testWorkerSettingsAreValidated(): void
    {
        [$values, $errors] = Settings::validate(['workers_backend' => 'docker', 'max_worker_processes' => 65]);
        self::assertArrayHasKey('workers_backend', $errors);
        self::assertArrayHasKey('max_worker_processes', $errors);
        self::assertSame('off', $values['workers_backend']);
        [$values, $errors] = Settings::validate(['workers_backend' => 'supervisor', 'max_worker_processes' => 0]);
        self::assertSame([], $errors);
        self::assertSame(['supervisor', 0], [$values['workers_backend'], $values['max_worker_processes']]);
    }

    // ------------------------------------------------------------ build and render

    private function report(array $groups, array $extra = []): array
    {
        return ['workers' => [array_merge([
            'site' => 'example-com',
            'php' => 'default',
            'base_path' => $this->home . '/domains/example.com',
            'has_release' => true,
            'groups' => $groups,
        ], $extra)]];
    }

    private function build(array $report, int $max = 4, string $backend = 'systemd'): array
    {
        $env = Env::detect();
        $b = $backend === 'systemd' ? new SystemdBackend($env) : new SupervisorBackend($env);
        return (new QueueWorkers($env))->build($this->pw, $this->home, $report, $max, $b);
    }

    public function testBuildMakesASpecPerRunningGroup(): void
    {
        [$desired, $notes] = $this->build($this->report([
            ['name' => 'default', 'processes' => 2],
            ['name' => 'mail', 'queues' => 'mail', 'enabled' => false],
        ]));
        $unit = QueueWorkers::unitName($this->user, 'example-com', 'default');
        self::assertSame([$unit], array_keys($desired));
        self::assertSame(2, $desired[$unit]['processes']);
        self::assertSame(['example-com' => ['mail' => 'disabled']], $notes);
        $cmd = $desired[$unit]['command'];
        self::assertSame(['/usr/bin/env', '-i', 'HOME=' . $this->home], array_slice($cmd, 0, 3));
        self::assertContains($this->home . '/domains/example.com', $cmd);
        self::assertContains(PHP_BINARY, $cmd);
        self::assertContains('example-com-default', $cmd);
    }

    public function testBuildRefusesWhatRootMustNotTrust(): void
    {
        [$d] = $this->build($this->report([['name' => 'a']], ['base_path' => '/etc']));
        self::assertSame([], $d, 'a base path outside the home directory');
        [$d, $n] = $this->build($this->report([['name' => 'a']], ['base_path' => $this->home . '/../other']));
        self::assertSame([], $d, 'a base path with ..');
        self::assertSame('base_path', $n['example-com']['a']);
        [$d, $n] = $this->build($this->report([['name' => 'a']], ['php' => '/bin/sh']));
        self::assertSame('php', $n['example-com']['a'], 'PHP must be a known version key');
        [$d, $n] = $this->build($this->report([['name' => 'a', 'queues' => "x\nRestart=no"]]));
        self::assertSame([], $d, 'invalid groups are dropped');
        [$d] = $this->build($this->report([['name' => 'a', 'queues' => "x\ny"]]));
        self::assertContains('--queue=x,y', array_values($d)[0]['command'], 'whitespace separates queues; it never reaches the unit');
        [$d] = $this->build(['workers' => [['site' => '../x', 'groups' => [['name' => 'a']]]]]);
        self::assertSame([], $d, 'invalid site ids are ignored');
        [$d, $n] = $this->build($this->report([['name' => 'a']], ['has_release' => false]));
        self::assertSame('no_release', $n['example-com']['a']);
    }

    public function testBuildEnforcesTheProcessLimit(): void
    {
        [$d, $n] = $this->build($this->report([['name' => 'a', 'processes' => 3], ['name' => 'b', 'processes' => 2], ['name' => 'c', 'processes' => 1]]), 4);
        self::assertCount(2, $d);
        self::assertSame(['b' => 'limit'], $n['example-com']);
    }

    public function testRenderSystemdAndSupervisor(): void
    {
        [$d] = $this->build($this->report([['name' => 'default', 'processes' => 2, 'timeout' => 120]]));
        $spec = array_values($d)[0];
        $env = Env::detect();
        $unit = (new SystemdBackend($env))->render($spec);
        self::assertStringContainsString("User={$this->user}\n", $unit);
        self::assertStringContainsString("TimeoutStopSec=150\n", $unit);
        self::assertStringContainsString('ExecStart=/usr/bin/env -i HOME=' . $this->home, $unit);
        self::assertStringContainsString('/bin/queue-worker.sh ' . $this->home . '/domains/example.com ', $unit);
        self::assertStringContainsString("Restart=always\n", $unit);

        [$d] = $this->build($this->report([['name' => 'default', 'processes' => 2, 'timeout' => 120]]), 4, 'supervisor');
        $conf = (new SupervisorBackend($env))->render(array_values($d)[0]);
        self::assertStringContainsString('[program:' . $spec['unit'] . "]\n", $conf);
        self::assertStringContainsString("numprocs=2\n", $conf);
        self::assertStringContainsString("user={$this->user}\n", $conf);
        self::assertStringContainsString("stopwaitsecs=150\n", $conf);
        self::assertStringContainsString("stdout_logfile=NONE\n", $conf);
    }

    public function testRenderRefusesUnsafeTokens(): void
    {
        [$d] = $this->build($this->report([['name' => 'default']]));
        $spec = array_values($d)[0];
        $spec['command'][] = '--queue=a b';
        $this->expectException(\InvalidArgumentException::class);
        (new SystemdBackend(Env::detect()))->render($spec);
    }

    public function testUnitNamesDoNotCollide(): void
    {
        self::assertNotSame(QueueWorkers::unitName('alice', 'x-y', 'a'), QueueWorkers::unitName('alice-x', 'y', 'a'));
        self::assertMatchesRegularExpression('/^lgd-alice-x-y-a-[0-9a-f]{6}$/', QueueWorkers::unitName('alice', 'x-y', 'a'));
    }

    // ------------------------------------------------------------ the dispatcher pass

    private function saveSettings(string $backend, int $max = 4): Settings
    {
        $env = Env::detect();
        Settings::save($env, ['workers_backend' => $backend, 'max_worker_processes' => $max] + Settings::DEFAULTS);
        return Settings::load($env);
    }

    private function saveSite(array $groups): void
    {
        $site = new Site();
        $site->id = 'example-com';
        $site->hostname = 'example.com';
        $site->basePath = $this->home . '/domains/example.com';
        $site->repo = 'acme/app';
        $site->workers = WorkerGroup::cleanList($groups);
        (new Sites($this->ud))->save($site);
    }

    private function tick(Settings $settings, ?array $eligible = null): void
    {
        (new QueueWorkers(Env::detect()))->tick($settings, $eligible ?? [$this->user]);
    }

    private function ctl(): string
    {
        $log = (string) @file_get_contents($this->ctlLog);
        @unlink($this->ctlLog);
        return $log;
    }

    private function userStatus(): array
    {
        return Store::read(QueueWorkers::statusFile(Env::detect(), $this->user));
    }

    public function testSystemdLifecycle(): void
    {
        $unit = QueueWorkers::unitName($this->user, 'example-com', 'default');
        $file = $this->tmp . '/systemd/' . $unit . '@.service';
        $settings = $this->saveSettings('systemd');
        $this->saveSite([['name' => 'default', 'processes' => 2]]);

        $this->tick($settings);
        self::assertFileExists($file);
        $ctl = $this->ctl();
        self::assertStringContainsString('systemctl daemon-reload', $ctl);
        self::assertStringContainsString("systemctl enable --now {$unit}@1.service {$unit}@2.service", $ctl);
        $status = $this->userStatus();
        self::assertSame('systemd', $status['backend']);
        self::assertSame('running', $status['sites']['example-com']['default']['state']);
        self::assertSame(2, $status['sites']['example-com']['default']['running']);
        self::assertSame(QueueWorkers::signature($this->home), $status['signature']);

        // Nothing changed: no sync, status only.
        $this->tick($settings);
        self::assertSame('', $this->ctl());

        // Fewer processes: the extra instance is stopped; the unit file is unchanged.
        $this->saveSite([['name' => 'default', 'processes' => 1]]);
        $this->tick($settings);
        $ctl = $this->ctl();
        self::assertStringContainsString("systemctl disable --now {$unit}@2.service", $ctl);
        self::assertStringNotContainsString('restart', $ctl);

        // Other settings: the unit is rewritten and restarted.
        $this->saveSite([['name' => 'default', 'processes' => 1, 'queues' => 'high,default']]);
        $this->tick($settings);
        self::assertStringContainsString("systemctl restart {$unit}@1.service", $this->ctl());
        self::assertStringContainsString('--queue=high,default', (string) file_get_contents($file));

        // Turned off in the site settings: stopped and removed.
        $this->saveSite([['name' => 'default', 'enabled' => false]]);
        $this->tick($settings);
        self::assertFileDoesNotExist($file);
        self::assertStringContainsString("systemctl disable --now {$unit}@1.service", $this->ctl());
        self::assertSame('disabled', $this->userStatus()['sites']['example-com']['default']['state']);
    }

    public function testFailedRunnerKeepsTheWorkers(): void
    {
        $unit = QueueWorkers::unitName($this->user, 'example-com', 'default');
        $settings = $this->saveSettings('systemd');
        $this->saveSite([['name' => 'default']]);
        $this->tick($settings);
        $this->ctl();

        putenv('GIT_DEPLOY_PHP_BIN=/bin/false');
        $this->saveSite([['name' => 'default', 'processes' => 2]]);
        $this->tick($settings);
        self::assertFileExists($this->tmp . '/systemd/' . $unit . '@.service');
        self::assertStringNotContainsString('disable', $this->ctl());
        self::assertStringContainsString('Could not read the worker settings', (string) $this->userStatus()['error']);
    }

    public function testUsersWhoLeaveLoseTheirWorkers(): void
    {
        $settings = $this->saveSettings('systemd');
        $this->saveSite([['name' => 'default']]);
        $this->tick($settings);
        $this->ctl();

        $this->tick($settings, []); // no access, suspended, deleted or no sites any more
        self::assertSame([], glob($this->tmp . '/systemd/*') ?: []);
        self::assertStringContainsString('systemctl disable --now', $this->ctl());
        self::assertFileDoesNotExist(QueueWorkers::statusFile(Env::detect(), $this->user));
    }

    public function testSwitchingProcessManagerMovesTheWorkers(): void
    {
        $unit = QueueWorkers::unitName($this->user, 'example-com', 'default');
        $this->saveSite([['name' => 'default']]);
        $this->tick($this->saveSettings('systemd'));
        $this->ctl();

        $this->tick($this->saveSettings('supervisor'));
        self::assertFileDoesNotExist($this->tmp . '/systemd/' . $unit . '@.service');
        self::assertFileExists($this->tmp . '/supervisor/' . $unit . '.conf');
        $ctl = $this->ctl();
        self::assertStringContainsString('systemctl disable --now', $ctl);
        self::assertStringContainsString("supervisorctl update {$unit}", $ctl);
        self::assertSame('supervisor', $this->userStatus()['backend']);

        $this->tick($this->saveSettings('off'));
        self::assertFileDoesNotExist($this->tmp . '/supervisor/' . $unit . '.conf');
        self::assertFileDoesNotExist(QueueWorkers::statusFile(Env::detect(), $this->user));
    }

    public function testWorkersWaitForTheFirstReleaseAndTheLimit(): void
    {
        unlink($this->home . '/domains/example.com/current/artisan');
        $this->saveSite([['name' => 'default', 'processes' => 2]]);
        $this->tick($this->saveSettings('systemd', 1));
        $st = $this->userStatus()['sites']['example-com']['default'];
        self::assertSame('not_started', $st['state']);
        self::assertStringContainsString('first deployment', $st['reason']);

        touch($this->home . '/domains/example.com/current/artisan');
        QueueWorkers::markDirty(Env::detect(), $this->user); // as after a deployment
        $this->tick($this->saveSettings('systemd', 1));
        $st = $this->userStatus()['sites']['example-com']['default'];
        self::assertSame('not_started', $st['state']);
        self::assertStringContainsString('allows 1 worker processes', $st['reason']);
    }

    public function testRemoveAll(): void
    {
        $this->saveSite([['name' => 'default']]);
        $this->tick($this->saveSettings('systemd'));
        // A unit the registry lost track of.
        $stray = $this->tmp . '/systemd/' . QueueWorkers::PREFIX . 'bob-x-a-000000@.service';
        file_put_contents($stray, '# ' . SystemdBackend::HEADER . "\n");
        $errors = (new QueueWorkers(Env::detect()))->removeAll();
        self::assertSame([], $errors);
        self::assertSame([], glob($this->tmp . '/systemd/*') ?: []);
    }
}
