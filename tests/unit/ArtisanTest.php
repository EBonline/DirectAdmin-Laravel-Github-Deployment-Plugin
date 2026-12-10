<?php

declare(strict_types=1);

namespace GitDeploy\Tests;

use GitDeploy\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;

final class ArtisanTest extends TestCase
{
    public function testSplitsWordsLikeAShellWithoutExpanding(): void
    {
        self::assertSame(['migrate', '--force'], Artisan::parse('  migrate   --force '));
        self::assertSame(['cache:forget', 'a key', "it's"], Artisan::parse("cache:forget 'a key' \"it's\""));
        self::assertSame(['say', 'a b', '"q"', 'c\\d'], Artisan::parse('say a\\ b "\\"q\\"" "c\\d"'));
        self::assertSame(['echo', '$HOME', '`id`', '$(id)', ';', '&&'], Artisan::parse('echo $HOME `id` $(id) ; &&'));
        self::assertSame(['set', ''], Artisan::parse("set ''"));
        self::assertSame(['--opt=a b'], Artisan::parse('--opt="a b"'));
    }

    public function testDropsAPhpArtisanPrefix(): void
    {
        self::assertSame(['about'], Artisan::parse('php artisan about'));
        self::assertSame(['about'], Artisan::parse('artisan about'));
        self::assertSame(['list'], Artisan::parse(''));
        self::assertSame(['list'], Artisan::parse('php artisan'));
    }

    /** @return array<string,array{string}> */
    public static function invalid(): array
    {
        return [
            'newline' => ["about\nid"],
            'open quote' => ['say "hello'],
            'trailing backslash' => ['say \\'],
            'option before command' => ['--env=production migrate:fresh'],
            'bad name' => ['../artisan'],
            'too long' => ['say ' . str_repeat('a', 1000)],
        ];
    }

    #[DataProvider('invalid')]
    public function testRefusesInvalidInput(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Artisan::parse($input);
    }

    public function testOptionsAloneAreAllowed(): void
    {
        self::assertSame(['--version'], Artisan::parse('--version'));
    }

    public function testRecognisesBlockedCommandsAndTheirAbbreviations(): void
    {
        self::assertSame('tinker', Artisan::blockedAs(['tinker']));
        self::assertSame('tinker', Artisan::blockedAs(['tink']));
        self::assertSame('queue:work', Artisan::blockedAs(['q:w', '--once']));
        self::assertSame('queue:work', Artisan::blockedAs(['QUEUE:WORK']));
        self::assertNull(Artisan::blockedAs(['queue:restart']));
        self::assertNull(Artisan::blockedAs(['db:show']));
        self::assertNull(Artisan::blockedAs(['horizon:terminate']));
        self::assertNull(Artisan::blockedAs(['--version']));
    }

    public function testRecognisesDestructiveCommands(): void
    {
        self::assertSame('migrate:fresh', Artisan::destructiveAs(['migrate:fresh', '--seed']));
        self::assertSame('migrate:fresh', Artisan::destructiveAs(['m:f']));
        self::assertSame('db:wipe', Artisan::destructiveAs(['db:wipe']));
        self::assertSame('key:generate', Artisan::destructiveAs(['key:gen', '--force']));
        self::assertSame('queue:clear', Artisan::destructiveAs(['queue:clear', 'redis']));
        self::assertNull(Artisan::destructiveAs(['migrate', '--force']));
        self::assertNull(Artisan::destructiveAs(['migrate:status']));
        self::assertNull(Artisan::destructiveAs(['queue:restart']));
    }

    public function testForcesAConfirmedDestructiveCommandPastLaravelsOwnQuestion(): void
    {
        self::assertSame(['migrate:fresh', '--force', '--seed'], Artisan::forced(['migrate:fresh', '--seed']));
        self::assertSame(['m:f', '--force'], Artisan::forced(['m:f']));
        self::assertSame(['db:seed', '--force', '--', '--force'], Artisan::forced(['db:seed', '--', '--force']));
        self::assertSame(['db:wipe', '--force'], Artisan::forced(['db:wipe', '--force']));
        self::assertSame(['queue:flush'], Artisan::forced(['queue:flush']), 'it has no --force option');
        self::assertSame(['migrate'], Artisan::forced(['migrate']), 'not destructive');
    }

    public function testAddsTheNonInteractiveFlagsOnceRightAfterTheCommand(): void
    {
        self::assertSame(['about', '--no-interaction', '--no-ansi'], Artisan::argv(['about']));
        self::assertSame(['say', '--no-ansi', '--no-interaction', '--', 'x'], Artisan::argv(['say', '--no-interaction', '--', 'x']));
        self::assertSame(['--no-interaction', '--no-ansi', '--version'], Artisan::argv(['--version']));
    }

    public function testDisplaysTheCommandQuotedWhereNeeded(): void
    {
        self::assertSame("php artisan cache:forget 'a key' 'it'\\''s' --force", Artisan::display(['cache:forget', 'a key', "it's", '--force']));
    }
}
