<?php

declare(strict_types=1);

namespace GitDeploy\Tests;

use GitDeploy\Credentials;
use GitDeploy\Env;
use GitDeploy\Site;
use GitDeploy\Slack;
use GitDeploy\UserData;
use GitDeploy\Validate;

final class SlackTest extends TestCase
{
    private const HOOK = 'https://hooks.slack.com/services/T000/B000/abcDEF123';

    private UserData $ud;

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->tmp . '/home');
        $this->ud = new UserData('alice', $this->tmp . '/home', '/bin/bash');
        $this->ud->ensure();
    }

    private static function site(): Site
    {
        return Site::fromArray(['id' => 'example-com', 'hostname' => 'example.com', 'repo' => 'acme/app']);
    }

    private static function entry(array $fields = []): array
    {
        return $fields + ['id' => '2612241200', 'type' => 'deploy', 'trigger' => 'auto', 'label' => 'a1b2c3d', 'sha' => 'a1b2c3d4e5',
            'message' => 'Fix login', 'author' => 'Dev', 'status' => 'success', 'error' => null, 'started_at' => 100, 'finished_at' => 175];
    }

    private static function body(array $message): string
    {
        return $message['attachments'][0]['blocks'][0]['text']['text'];
    }

    public function testWebhookValidation(): void
    {
        self::assertTrue(Validate::slackWebhook(self::HOOK));
        foreach ([
            '', 'http://hooks.slack.com/services/T0/B0/x', 'https://hooks.slack.com.evil.test/services/T0/B0/x',
            'https://hooks.slack.com@evil.test/services/T0/B0/x', 'https://hooks.slack.com/services/T0/B0', 'https://127.0.0.1/services/T0/B0/x',
            self::HOOK . '/../x', self::HOOK . '?a=b', self::HOOK . "\n",
        ] as $bad) {
            self::assertFalse(Validate::slackWebhook($bad), $bad);
        }
    }

    public function testPanelUrl(): void
    {
        self::assertSame('https://server.example.com:2222', Validate::panelUrl(' https://Server.example.com:2222/ '));
        self::assertSame('http://10.0.0.1', Validate::panelUrl('http://10.0.0.1'));
        self::assertSame('https://[::1]:2222', Validate::panelUrl('https://[::1]:2222'));
        foreach (['', 'server.example.com', 'javascript:alert(1)', 'https://a.test/x', 'https://u@a.test', 'https://a.test:0', 'https://a.test:70000', 'https://a.test|x', 'https://a.test?x'] as $bad) {
            self::assertNull(Validate::panelUrl($bad), $bad);
        }
    }

    public function testChoiceFiltersResults(): void
    {
        self::assertTrue(Slack::wants('all', 'success'));
        self::assertTrue(Slack::wants('all', 'failed'));
        self::assertFalse(Slack::wants('all', 'running'));
        self::assertFalse(Slack::wants('failures', 'success'));
        self::assertTrue(Slack::wants('failures', 'failed'));
        self::assertTrue(Slack::wants('failures', 'failed_after_activation'));
        self::assertFalse(Slack::wants('off', 'failed'));
        self::assertSame('all', self::site()->slackNotify, 'sites saved before this setting report everything');
        self::assertSame('all', Site::fromArray(['slack_notify' => 'x'])->slackNotify);
        self::assertSame('off', Site::fromArray(['slack_notify' => 'off'])->toArray()['slack_notify']);
    }

    public function testTitlePerOutcome(): void
    {
        $title = static fn (array $f): string => Slack::message(self::site(), self::entry($f), null)['text'];
        self::assertStringContainsString('a1b2c3d was deployed to *example.com*', $title([]));
        self::assertStringContainsString('Deployment of a1b2c3d to *example.com* failed', $title(['status' => 'failed']));
        self::assertStringContainsString('is live on *example.com*, but', $title(['status' => 'failed_after_activation']));
        self::assertStringContainsString('was rolled back to a1b2c3d', $title(['type' => 'rollback']));
        self::assertStringContainsString('Rollback of *example.com* to a1b2c3d failed', $title(['type' => 'rollback', 'status' => 'failed']));
    }

    public function testBodyAndLinks(): void
    {
        $slack = new Slack(Env::detect(), $this->ud);
        $log = $slack->logUrl('https://da.test:2222', 'example-com', '2612241200');
        self::assertSame('https://da.test:2222/CMD_PLUGINS/plugin/log.html?site=example-com&id=2612241200', $log);
        self::assertNull($slack->logUrl(null, 'example-com', '2612241200'));

        $body = self::body(Slack::message(self::site(), self::entry(), $log));
        self::assertStringContainsString('Fix login (Dev)', $body);
        self::assertStringContainsString('Testing · Automatic · Commit a1b2c3d · Took 1m 15s', $body);
        self::assertStringContainsString('<https://da.test:2222/CMD_PLUGINS/plugin/log.html?site=example-com&amp;id=2612241200|View log in DirectAdmin>', $body);
        self::assertStringContainsString('<https://github.com/acme/app/commit/a1b2c3d4e5|View on GitHub>', $body);

        $bare = self::body(Slack::message(self::site(), ['id' => 'x', 'status' => 'failed', 'error' => 'Broken'], null));
        self::assertStringNotContainsString('<', $bare);
        self::assertStringContainsString('*Error:* Broken', $bare);
    }

    public function testTextCannotAddLinksOrMentionsAndIsShortened(): void
    {
        $body = self::body(Slack::message(self::site(), self::entry([
            'message' => "<!channel> a & b\n<https://evil.test|x>", 'error' => str_repeat('é', 5000), 'sha' => null,
        ]), null));
        self::assertStringContainsString('&lt;!channel&gt; a &amp; b &lt;https://evil.test|x&gt;', $body);
        self::assertStringNotContainsString('<', $body);
        self::assertLessThan(3000, strlen($body));
        self::assertStringContainsString("Bad \u{FFFD} text", self::body(Slack::message(self::site(), self::entry(['error' => "Bad \xff text"]), null)));
    }

    public function testSiteWebhookReplacesTheGlobalOne(): void
    {
        $c = new Credentials($this->ud);
        self::assertNull($c->slackWebhookFor('example-com'));
        $c->setSlackWebhook(self::HOOK);
        $c->setSiteSlackWebhook('example-com', self::HOOK . 'site');
        self::assertSame(self::HOOK . 'site', $c->slackWebhookFor('example-com'));
        self::assertSame(self::HOOK, $c->slackWebhookFor('other'));
        $c->setSiteSlackWebhook('example-com', null);
        self::assertSame(self::HOOK, $c->slackWebhookFor('example-com'));
    }

    public function testTokensAndWebhooksDoNotEraseEachOther(): void
    {
        $c = new Credentials($this->ud);
        $c->setDefault('token-a');
        $c->setSlackWebhook(self::HOOK);
        $c->setPanelUrl('https://da.test:2222');
        $c->setSite('example-com', 'token-b');
        $c->setDefault(null);
        self::assertSame(self::HOOK, $c->slackWebhook());
        self::assertSame('https://da.test:2222', $c->panelUrl());
        self::assertSame('token-b', $c->siteToken('example-com'));
    }
}
