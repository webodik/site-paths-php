<?php

declare(strict_types=1);

namespace SitePaths\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SitePaths\Part;
use SitePaths\Paths;

final class PathsTest extends TestCase
{
    private static function nobody(): callable
    {
        return static fn (): bool => false;
    }

    /** One of the lists every implementation is held to. */
    private static function vectors(string $name): array
    {
        return json_decode(file_get_contents(__DIR__ . '/vectors/' . $name), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testEverySpellingInTheListEveryImplementationIsHeldToReadsAsTheListSays(): void
    {
        $held = 0;
        foreach (self::vectors('plain.json')['groups'] as $group) {
            foreach ($group['cases'] as [$spelled, $read]) {
                self::assertSame($read, Paths::plain($spelled), $spelled . ': ' . $group['why']);
                $held++;
            }
        }
        self::assertGreaterThanOrEqual(51, $held);
    }

    public function testAWallKeepsEveryPathInTheListAndLeavesTheRest(): void
    {
        $listed = self::vectors('wall.json');
        foreach ($listed['parts'] as $one) {
            $kept = new Part($one['under'], null, self::nobody(), self::nobody());
            foreach ($one['kept'] as $path) {
                self::assertTrue($kept->covers($path), $one['under'] . ' does not keep ' . $path);
            }
            foreach ($one['left'] as $path) {
                self::assertFalse($kept->covers($path), $one['under'] . ' keeps ' . $path);
            }
        }
        // A path with more segments than a path is read to is kept by
        // every wall, wherever it leads.
        $staff = new Part('/admin', null, self::nobody(), self::nobody());
        self::assertFalse($staff->covers(str_repeat('/x', $listed['deepest'])));
        self::assertTrue($staff->covers(str_repeat('/x', $listed['deepest'] + 1)));
    }

    public function testAPatternIsTriedOnEveryPlaceAPathStandsAt(): void
    {
        $maps = new Part(null, '~\.js\.map$~', self::nobody(), self::nobody());
        self::assertTrue($maps->covers('/assets/app.js.map'));
        self::assertTrue($maps->covers('/assets/app.js.map/../x'));
        self::assertFalse($maps->covers('/assets/app.js'));
    }

    public function testAPatternWithACapitalLetterKeepsWhatItNames(): void
    {
        // A path is read in small letters, so a pattern is tried in
        // either case: one with a capital would fit nothing as it is
        // written, and its wall would keep nothing.
        foreach ([['~^/Orders/[^/]+$~', '/Orders/17'], ['~^/Orders/[^/]+$~', '/orders/17'], ['{^/invoices/INV-[A-Z]{2}\d+$}u', '/invoices/INV-AB12'], ['~^/Orders/[^/]+$~i', '/Orders/17']] as [$pattern, $path]) {
            $part = new Part(null, $pattern, self::nobody(), self::nobody());
            self::assertTrue($part->covers($path), "$pattern at $path");
            self::assertFalse($part->covers('/about'), $pattern);
        }
    }

    public function testAPatternThatCannotBeTriedOnAPathKeepsIt(): void
    {
        // The engine gives up on this pattern for this path, and says
        // neither that it fits nor that it does not.
        $pattern = '~^/(a+)+$~';
        $path = '/' . str_repeat('a', 40) . '!';
        self::assertFalse(preg_match($pattern, $path));
        self::assertTrue((new Part(null, $pattern, self::nobody(), self::nobody()))->covers($path));
    }

    public function testAPartIsUnderAPathOrFitsAPatternThatIsOne(): void
    {
        // No part, two, a pattern that is none, and a start that names
        // nothing: a setting that was not made keeps no site by itself.
        foreach ([[null, null], ['/admin', '~x~'], [null, 'no delimiters'], ['', null], [' ', null], [null, '~~'], [null, '{ }i']] as [$under, $match]) {
            try {
                new Part($under, $match, self::nobody(), self::nobody());
                self::fail('a part was made of ' . json_encode([$under, $match]));
            } catch (InvalidArgumentException) {
            }
        }
        self::assertTrue((new Part('/Admin/', null, self::nobody(), self::nobody()))->covers('/admin/users'));
        // The whole of a site is kept by naming its top.
        self::assertTrue((new Part('/', null, self::nobody(), self::nobody()))->covers('/about'));
    }

    public function testOnlyTrueLetsACallerInAndWhatGoesWrongIsReported(): void
    {
        $reported = [];
        $with = static function (callable $allow) use (&$reported): bool {
            $report = static function (\Throwable $failed) use (&$reported): void {
                $reported[] = $failed->getMessage();
            };

            return (new Part('/admin', null, $allow, $report))->allows('the request');
        };
        self::assertTrue($with(static fn (string $request): bool => $request === 'the request'));
        self::assertFalse($with(static fn (): int => 1));
        self::assertFalse($with(static fn (): bool => false));
        self::assertSame([], $reported);
        // A failure, and a mistake such as a class that was not
        // imported, keep the caller out and are reported.
        self::assertFalse($with(static fn () => throw new \RuntimeException('the session store is down')));
        self::assertFalse($with(static fn (\No\Such\Request $request): bool => true));
        self::assertCount(2, $reported);
        self::assertSame('the session store is down', $reported[0]);
        // A report that fails itself changes nothing.
        $silenced = new Part('/admin', null, static fn () => throw new \RuntimeException('down'), static fn () => throw new \RuntimeException('the log is down'));
        self::assertFalse($silenced->allows('the request'));
    }

    public function testThePathOfAnAddressAsItWasSent(): void
    {
        self::assertSame('/admin/users', Part::sent('/admin/users?page=2'));
        // A proxy is asked with the whole address.
        self::assertSame('/admin/users', Part::sent('http://shop.internal/admin/users?x=1'));
        self::assertSame('/', Part::sent('http://shop.internal'));
        // An address inside a path is a part of that path.
        self::assertSame('/go/http://elsewhere.internal/admin', Part::sent('/go/http://elsewhere.internal/admin'));
        // What is no address has no path to read.
        self::assertNull(Part::sent('*'));
    }
}
