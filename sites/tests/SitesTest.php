<?php

declare(strict_types=1);

namespace SitePaths\Sites;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Site.php';

/**
 * Each small site behind a real server, asked by hand and by the one
 * check there is.
 *
 * The check is the command of the package `site-paths` at npm, which
 * asks a site written in anything. It is run only where
 * `SITE_PATHS_CHECK` names it, with its version, so that the tests
 * fetch and run nothing by themselves:
 *
 *     SITE_PATHS_CHECK="npx --yes --package site-paths@0.1.7 site-paths-check" vendor/bin/phpunit -c sites
 *
 * Where it is not named, the tests that need it are skipped, except
 * where the tests run for everybody (`CI` is set): there it has to be
 * named.
 */
final class SitesTest extends TestCase
{
    /** Dots where a route has a parameter, written as a browser would not. */
    private const DOTS = ['/admin/..', '/admin/%2e%2e', '/admin/%2e%2e/users', '/admin/.%2E/users', '/admin/..;/users', '/x/../admin/%2e%2e/users'];

    /**
     * The staff's routes asked with the whole address, as a proxy is
     * asked: a server finds the route by the path in it all the same.
     */
    private const WHOLE = ['http://shop.internal/admin/users', 'http://shop.internal/admin/%2e%2e/users'];

    /** @return iterable<string, array{string}> */
    public static function sites(): iterable
    {
        yield 'Slim' => ['slim'];
        yield 'Laravel' => ['laravel'];
    }

    /** @return list<string> */
    private function check(): array
    {
        $named = trim((string) getenv('SITE_PATHS_CHECK'));
        if ($named === '') {
            if (getenv('CI')) {
                self::fail('SITE_PATHS_CHECK names no command of the check');
            }
            self::markTestSkipped('SITE_PATHS_CHECK names no command of the check');
        }

        return preg_split('/\s+/', $named);
    }

    #[DataProvider('sites')]
    public function testBehindTheWallWhoeverIsKeptOutIsAnsweredAlike(string $name): void
    {
        $site = new Site($name, 'on');
        // A route that is there, a name that is not, and dots where a
        // route has a parameter are all answered alike, and no cache
        // between may keep what a caller who is kept out got.
        $missing = $site->asked('/admin/qzvkp');
        self::assertSame([404, ['no-store', 'private'], null], [$missing['status'], $missing['caches'], $missing['location']], $site->log());
        $answer = static fn (array $got): array => [$got['status'], $got['body'], $got['caches'], $got['location']];
        foreach (['/admin/users', '/admin/x/users', '/admin/users/', ...self::DOTS, ...self::WHOLE] as $path) {
            self::assertSame($answer($missing), $answer($site->asked($path)), $path);
        }
        self::assertSame($answer($missing), $answer($site->asked('/admin/users', $site->cookie('customer'))));
        // It is the page the site itself answers with for a path it
        // does not have.
        $outside = $site->asked('/qzvkp');
        self::assertSame([$outside['status'], $outside['body']], [$missing['status'], $missing['body']]);
        // The staff go on to the routes, and the rest of the site is as it was.
        $staff = $site->cookie('staff');
        foreach (['/admin/users', '/admin/x/users'] as $path) {
            $got = $site->asked($path, $staff);
            self::assertSame([200, 'rows'], [$got['status'], $got['body']], $path . $site->log());
        }
        self::assertSame([200, 'the shop'], array_slice(array_values($site->asked('/')), 0, 2));
    }

    #[DataProvider('sites')]
    public function testBehindTheWallTheCheckFindsNothingThatTells(string $name): void
    {
        $check = $this->check();
        [$code, $said] = (new Site($name, 'on'))->checked($check);
        self::assertSame(0, $code, $said);
    }

    #[DataProvider('sites')]
    public function testWithNoWallTheCheckFails(string $name): void
    {
        $check = $this->check();
        [$code, $said] = (new Site($name, 'off'))->checked($check);
        self::assertSame(1, $code, $said);
        self::assertStringContainsString('FAIL', $said);
    }

    public function testLaravelFindsARouteByMoreThanOneSpellingAndTheWallKeepsEach(): void
    {
        // With the script's own name before the path, with a slash
        // after it, and with dots where a route has a parameter,
        // Laravel finds a route by itself.
        $spelled = ['/index.php/admin/users', '/admin/users/', '/admin/%75sers', '/admin/%2e%2e/users'];
        $open = new Site('laravel', 'off');
        foreach ($spelled as $path) {
            self::assertSame(401, $open->asked($path)['status'], $path);
        }
        $walled = new Site('laravel', 'on');
        $missing = $walled->asked('/admin/qzvkp');
        foreach ($spelled as $path) {
            self::assertSame([$missing['status'], $missing['body']], array_slice(array_values($walled->asked($path)), 0, 2), $path);
        }
    }

    public function testOnLaravelNoSessionIsMadeForWhoeverIsKeptOutNorForARouteThatKeepsNone(): void
    {
        $site = new Site('laravel', 'on');
        // A route that keeps no session, as one for a machine does, and
        // a stranger's asking for the part.
        foreach (['/up', '/up', '/up', '/admin/users', '/admin/qzvkp', '/admin/%2e%2e/users'] as $path) {
            self::assertSame([], $site->asked($path)['cookies'], $path);
        }
        // A cookie that names no session of the site's opens none.
        self::assertSame(404, $site->asked('/admin/users', 'laravel_session=of-nobody')['status']);
        self::assertSame(0, $site->sessions());
        // A customer's session is read, and neither answered with a
        // cookie nor made anew.
        $customer = $site->cookie('customer');
        $made = $site->sessions();
        self::assertSame([404, []], [$site->asked('/admin/users', $customer)['status'], $site->asked('/admin/users', $customer)['cookies']]);
        self::assertSame($made, $site->sessions());
        // The site with no wall is Laravel as it is installed.
        $stock = new Site('laravel', 'off');
        self::assertSame([], $stock->asked('/up')['cookies']);
        self::assertSame(0, $stock->sessions());
    }

    public function testOnLaravelTheWallStandsWhereASessionWaitsItsTurn(): void
    {
        // Laravel can have a request wait for the one before it of the
        // same session, which it does only once a route is found.
        $site = new Site('laravel', 'on', ['SESSION_BLOCK' => 'true', 'CACHE_STORE' => 'file']);
        self::assertSame(200, $site->asked('/')['status'], $site->log());
        $got = $site->asked('/admin/users', $site->cookie('staff'));
        self::assertSame([200, 'rows'], [$got['status'], $got['body']], $site->log());
    }

    public function testOnLaravelACallerWhoIsOnlyRememberedIsKeptOutUnlessTheSiteOpensItsSessionForEveryRequest(): void
    {
        $site = new Site('laravel', 'on');
        $remembered = $site->remembered('staff');
        self::assertSame(404, $site->asked('/admin/users', $remembered)['status']);
        // A page outside the part signs such a caller in again.
        $account = $site->asked('/account', $remembered);
        self::assertSame([200, 'your account'], [$account['status'], $account['body']]);
        // A site that opens its session for every request itself has
        // the wall ask after that, and a caller it remembers is let in.
        $open = new Site('laravel', 'on', ['SESSION' => 'global']);
        $got = $open->asked('/admin/users', $open->remembered('staff'));
        self::assertSame([200, 'rows'], [$got['status'], $got['body']], $open->log());
        self::assertSame(404, $open->asked('/admin/users')['status']);
    }

    public function testOnLaravelTheDecisionCanReadTheSessionAsWellAsTheUser(): void
    {
        $site = new Site('laravel', 'on', ['ALLOW' => 'session']);
        $got = $site->asked('/admin/users', $site->cookie('staff'));
        self::assertSame([200, 'rows'], [$got['status'], $got['body']], $site->log());
        self::assertSame(404, $site->asked('/admin/users', $site->cookie('customer'))['status']);
        self::assertSame(404, $site->asked('/admin/users')['status']);
    }

    public function testOnLaravelWhatGoesWrongInTheDecisionKeepsTheCallerOutAndIsReported(): void
    {
        $site = new Site('laravel', 'on', ['ALLOW' => 'failing']);
        self::assertSame(404, $site->asked('/admin/users', $site->cookie('staff'))['status']);
        self::assertStringContainsString('the list of the staff could not be read', $site->log());
    }

    public function testOnLaravelNothingInTheAnswerTellsThatAPartIsKeptWhereTheSitesPageSaysTheSameOfCaches(): void
    {
        $site = new Site('laravel', 'on');
        self::assertSame($site->asked('/qzvkp'), $site->asked('/admin/qzvkp'));
    }

    public function testOnLaravelAPageOfTheOwnersAnswersAndWhereItFailsLaravelsOwn(): void
    {
        // Whatever the owner's page says of a cache, no cache between may keep it.
        $own = (new Site('laravel', 'on', ['MISSING' => 'own']))->asked('/admin/users');
        self::assertSame([404, 'nothing here', ['no-store', 'private']], [$own['status'], $own['body'], $own['caches']]);
        $failing = new Site('laravel', 'on', ['MISSING' => 'failing']);
        $inside = $failing->asked('/admin/users');
        $outside = $failing->asked('/qzvkp');
        self::assertSame([404, $outside['body'], ['no-store', 'private']], [$inside['status'], $inside['body'], $inside['caches']]);
        self::assertStringContainsString('the page could not be made', $failing->log());
        // So where it returns what is no response.
        $none = new Site('laravel', 'on', ['MISSING' => 'none']);
        self::assertSame([404, $outside['body']], [$none->asked('/admin/users')['status'], $none->asked('/admin/users')['body']]);
        self::assertStringContainsString('returned no response', $none->log());
    }

    /** @return iterable<string, array{string}> */
    public static function sitesWithAWallBehindTheLookup(): iterable
    {
        yield 'Slim' => ['slim'];
        yield 'Laravel' => ['laravel'];
    }

    #[DataProvider('sitesWithAWallBehindTheLookup')]
    public function testAWallThatIsRunAfterARouteWasFoundSaysSoAndDoesNotAnswer(string $name): void
    {
        $site = new Site($name, 'route');
        self::assertSame(500, $site->asked('/admin/users')['status']);
        self::assertStringContainsString('A wall was run after a route was found', $site->log());
    }
}
