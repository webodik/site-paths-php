<?php

declare(strict_types=1);

namespace SitePaths\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SitePaths\Psr15\Wall;

final class Psr15WallTest extends TestCase
{
    /** How often the small site was asked. */
    private int $reached = 0;

    /** A small site: it says which path it was asked for. */
    private function site(): RequestHandlerInterface
    {
        return new class ($this->reached) implements RequestHandlerInterface {
            public function __construct(private int &$reached)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached++;

                return new Response(200, [], 'site ' . $request->getUri()->getPath());
            }
        };
    }

    private function wall(mixed ...$told): Wall
    {
        return new Wall(new Psr17Factory(), ...$told + ['allow' => static fn (): bool => false]);
    }

    /** Asks a wall before the small site as a server would, for a path as it is written. */
    private function asked(Wall $wall, string $written, string $method = 'GET', ?string $passedOn = null): ResponseInterface
    {
        $request = new ServerRequest($method, $passedOn ?? explode('?', $written)[0], [], null, '1.1', ['REQUEST_URI' => $written]);

        return $wall->process($request, $this->site());
    }

    public function testWhoeverIsNotLetInIsAnsweredAlikeForEveryPathOfThePart(): void
    {
        $listed = json_decode(file_get_contents(__DIR__ . '/vectors/wall.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($listed['parts'] as $one) {
            $kept = $this->wall(under: $one['under']);
            foreach ($one['kept'] as $path) {
                $answer = $this->asked($kept, $path);
                self::assertSame([404, "Not Found\n", 'private, no-store'], [$answer->getStatusCode(), (string) $answer->getBody(), $answer->getHeaderLine('Cache-Control')], $one['under'] . ' does not keep ' . $path);
            }
            foreach ($one['left'] as $path) {
                self::assertSame(200, $this->asked($kept, $path)->getStatusCode(), $one['under'] . ' keeps ' . $path);
            }
        }
    }

    public function testTheDecisionIsGivenTheRequestAndOnlyTrueLetsACallerIn(): void
    {
        $staff = $this->wall(under: '/admin', allow: static fn (ServerRequestInterface $request): bool => $request->getAttribute('who') === 'staff');
        $as = fn (?string $who): ResponseInterface => $staff->process((new ServerRequest('GET', '/admin/users'))->withAttribute('who', $who), $this->site());
        self::assertSame('site /admin/users', (string) $as('staff')->getBody());
        self::assertSame(404, $as('customer')->getStatusCode());
        // What goes wrong in it keeps the caller out, and is written
        // to PHP's log.
        $log = tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $log);
        try {
            self::assertSame(404, $this->asked($this->wall(under: '/admin', allow: static fn () => throw new \RuntimeException('the session store is down')), '/admin/users')->getStatusCode());
            self::assertStringContainsString('the session store is down', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
    }

    public function testACallerWhoIsKeptOutIsAnsweredByTheSitesOwnPageAndTheSiteIsNotAsked(): void
    {
        $own = static fn (): ResponseInterface => new Response(404, ['Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=60'], '<h1>no such page</h1>');
        $kept = $this->wall(under: '/admin', missing: $own);
        $there = $this->asked($kept, '/admin/users?page=2');
        $notThere = $this->asked($kept, '/admin/qzvkp');
        self::assertSame([404, '<h1>no such page</h1>', 'text/html'], [$there->getStatusCode(), (string) $there->getBody(), $there->getHeaderLine('Content-Type')]);
        self::assertSame([$there->getStatusCode(), (string) $there->getBody()], [$notThere->getStatusCode(), (string) $notThere->getBody()]);
        self::assertSame(0, $this->reached);
        // Whatever the page says of a cache, no cache between may keep it.
        self::assertSame('private, no-store', $there->getHeaderLine('Cache-Control'));
        // A page that fails, and one that is no answer, are answered for with the wall's own.
        $log = tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $log);
        try {
            foreach ([static fn () => throw new \RuntimeException('the page could not be made'), static fn (): string => 'nothing here'] as $failing) {
                $answer = $this->asked($this->wall(under: '/admin', missing: $failing), '/admin/users');
                self::assertSame([404, "Not Found\n", 'private, no-store'], [$answer->getStatusCode(), (string) $answer->getBody(), $answer->getHeaderLine('Cache-Control')]);
            }
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
        // A question without a body is answered without one.
        $head = $this->asked($this->wall(under: '/admin'), '/admin/users', 'HEAD');
        self::assertSame([404, '', '10'], [$head->getStatusCode(), (string) $head->getBody(), $head->getHeaderLine('Content-Length')]);
    }

    public function testWhereTheDecisionCouldNotBeHadAWallWithAPatternGivesItsOwnersOwnAnswerForThat(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $log);
        try {
            $single = '~^/orders/[^/]+$~';
            $tryAgain = static fn (): ResponseInterface => new Response(503, ['Cache-Control' => 'public, max-age=60', 'Retry-After' => '5'], 'try again in a moment');
            $down = static fn () => throw new \RuntimeException('the store is down');
            $answer = $this->asked($this->wall(match: $single, allow: $down, undecided: $tryAgain), '/orders/17');
            self::assertSame(
                [503, 'try again in a moment', 'private, no-store', '5'],
                [$answer->getStatusCode(), (string) $answer->getBody(), $answer->getHeaderLine('Cache-Control'), $answer->getHeaderLine('Retry-After')]
            );
            self::assertSame(0, $this->reached);
            self::assertStringContainsString('the store is down', (string) file_get_contents($log));
            // A decision that was made, and was no: as for an order that is not there.
            self::assertSame(404, $this->asked($this->wall(match: $single, undecided: $tryAgain), '/orders/17')->getStatusCode());
            // Where that answer fails or is none, the caller is kept out.
            foreach ([static fn () => throw new \RuntimeException('no page for it'), static fn (): string => 'try again'] as $broken) {
                $kept = $this->asked($this->wall(match: $single, allow: $down, undecided: $broken), '/orders/17');
                self::assertSame([404, "Not Found\n", 'private, no-store'], [$kept->getStatusCode(), (string) $kept->getBody(), $kept->getHeaderLine('Cache-Control')]);
            }
            self::assertStringContainsString('no page for it', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
        // It is for a wall with a pattern: under a part it would say that the part is kept.
        $this->expectException(\InvalidArgumentException::class);
        $this->wall(under: '/admin', undecided: static fn (): ResponseInterface => new Response(503));
    }

    public function testAPathIsReadAsItWasSentAndAsItIsPassedOn(): void
    {
        $kept = $this->wall(under: '/admin');
        // Something above the wall wrote the path anew.
        self::assertSame(404, $this->asked($kept, '/admin/../about', passedOn: '/about')->getStatusCode());
        self::assertSame(404, $this->asked($kept, '/about', passedOn: '/admin/users')->getStatusCode());
        // A proxy is asked with the whole address.
        self::assertSame(404, $this->asked($kept, 'http://shop.internal/admin/users', passedOn: '/')->getStatusCode());
        // What follows the question mark is no path.
        self::assertSame(200, $this->asked($kept, '/about?next=/admin/users')->getStatusCode());
        // A server that says nothing of how the path was written.
        self::assertSame(404, $kept->process(new ServerRequest('GET', '/admin/users'), $this->site())->getStatusCode());
        self::assertSame(200, $kept->process(new ServerRequest('GET', '/about'), $this->site())->getStatusCode());
        // One that says it by the request's target alone, which a site
        // may find its routes by.
        $target = static fn (string $sent): ServerRequest => (new ServerRequest('GET', '/about'))->withRequestTarget($sent);
        self::assertSame(404, $kept->process($target('/admin/users?page=2'), $this->site())->getStatusCode());
        self::assertSame(404, $kept->process($target('http://shop.internal//admin/users'), $this->site())->getStatusCode());
        self::assertSame(200, $kept->process($target('*'), $this->site())->getStatusCode());
    }

    public function testAWallThatIsRunAfterARouteWasFoundSaysSoAndDoesNotAnswer(): void
    {
        // What Slim and Mezzio leave on a request once they have looked
        // its route up.
        foreach (['__routingResults__', 'Mezzio\\Router\\RouteResult'] as $left) {
            try {
                $this->wall(under: '/admin')->process((new ServerRequest('GET', '/admin/users'))->withAttribute($left, new \stdClass()), $this->site());
                self::fail('a wall answered after ' . $left);
            } catch (\LogicException $said) {
                self::assertStringContainsString('after a route was found', $said->getMessage());
            }
        }
        self::assertSame(0, $this->reached);
    }

    public function testWhatGoesWrongInTheOwnersCodeIsWrittenToThePhpLog(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $log);
        try {
            $failing = $this->wall(under: '/admin', allow: static fn (\No\Such\Request $request): bool => true, missing: static fn () => throw new \RuntimeException('the page could not be made'));
            self::assertSame(404, $this->asked($failing, '/admin/users')->getStatusCode());
            $written = (string) file_get_contents($log);
            self::assertStringContainsString('No\\Such\\Request', $written);
            self::assertStringContainsString('the page could not be made', $written);
            // So is an answer that is none.
            self::assertSame(404, $this->asked($this->wall(under: '/admin', missing: static fn (): string => 'nothing here'), '/admin/users')->getStatusCode());
            self::assertStringContainsString('returned no response', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
    }
}
