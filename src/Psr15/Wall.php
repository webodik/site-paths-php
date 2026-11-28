<?php

declare(strict_types=1);

namespace SitePaths\Psr15;

use LogicException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SitePaths\Part;
use Throwable;
use UnexpectedValueException;

/**
 * A wall for PSR-15: Slim, Mezzio and whatever else takes its
 * middleware.
 *
 *     $app->addRoutingMiddleware();
 *     $app->add(new Wall($app->getResponseFactory(), under: '/admin', allow: fn (ServerRequestInterface $request) => isStaff($request)));
 *
 * Put it where it runs before the routes are looked up, and after
 * whatever says who is signed in. In Slim the middleware that is added
 * last runs first, so add the wall after the routing middleware and
 * before the session's. A wall that is run after a route was found says
 * so and does not answer: by then the framework has answered already
 * for a path with no route and for a method a route does not take.
 */
final class Wall implements MiddlewareInterface
{
    /**
     * What Slim and Mezzio leave on a request once they have looked its
     * route up.
     */
    private const LEFT_BY_ROUTING = ['__routingResults__', '__route__', 'Mezzio\\Router\\RouteResult'];

    private readonly Part $part;

    /** @var null|callable(ServerRequestInterface): mixed */
    private readonly mixed $missing;

    /**
     * @param ResponseFactoryInterface $responses Makes the wall's own
     *     answer.
     * @param callable(ServerRequestInterface): mixed $allow The site's
     *     own decision: given the request, it answers true for a caller
     *     who is let in. Anything else, and whatever goes wrong in it,
     *     mean that the caller is not; what went wrong is written to
     *     PHP's log. It is not cut short: give what it asks a time of
     *     its own to answer in.
     * @param ?string $under The start of the part, as a visitor asks
     *     for it: the path itself and everything below it, however a
     *     request spells it.
     * @param ?string $match A pattern for the paths that are kept, in
     *     place of $under, as preg_match takes one.
     * @param null|callable(ServerRequestInterface): mixed $missing
     *     Answers a caller who is kept out, in place of the wall's own
     *     bare 404: given the request, it returns the site's page for a
     *     path it does not have. It is not the site: nothing that is
     *     kept out is passed on to the site. Where it fails or returns
     *     no response, the bare 404 is answered.
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        callable $allow,
        ?string $under = null,
        ?string $match = null,
        ?callable $missing = null,
    ) {
        $this->part = new Part($under, $match, $allow, static function (Throwable $failed): void {
            error_log('A wall went on without its owner\'s code, which failed: ' . $failed);
        });
        $this->missing = $missing;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        foreach (self::LEFT_BY_ROUTING as $left) {
            if ($request->getAttribute($left) !== null) {
                throw new LogicException(
                    'A wall was run after a route was found. There the framework has answered already for a path '
                    . 'with no route and for a method a route does not take, which tells a route that is there from a '
                    . 'name that is not. Put the wall where it runs before the routes are looked up: in Slim, add it '
                    . 'after the routing middleware.'
                );
            }
        }
        // A request's path as the server passes it on, and as it was
        // sent: something above the wall may have written it anew, and
        // a site may find its routes by any of them.
        $spelled = [$request->getUri()->getPath()];
        $server = $request->getServerParams()['REQUEST_URI'] ?? null;
        foreach ([$request->getRequestTarget(), is_string($server) ? $server : ''] as $target) {
            $sent = Part::sent($target);
            if ($sent !== null) {
                $spelled[] = $sent;
            }
        }
        if (! $this->part->covers(...$spelled) || $this->part->allows($request)) {
            return $handler->handle($request);
        }

        // Whoever made the answer, no cache between may keep it.
        return $this->refuse($request)->withHeader('Cache-Control', Part::KEPT_BY_NO_CACHE);
    }

    /** Answers a caller who is kept out, whatever goes wrong in it. */
    private function refuse(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->missing !== null) {
            try {
                $answer = ($this->missing)($request);
            } catch (Throwable $failed) {
                $this->part->failed($failed);
                $answer = null;
            }
            if ($answer instanceof ResponseInterface) {
                return $answer;
            }
            $this->part->failed(new UnexpectedValueException('what answers a caller who is kept out returned no response'));
        }
        $answer = $this->responses->createResponse(404)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Content-Length', (string) strlen(Part::NOTHING_THERE));
        if ($request->getMethod() !== 'HEAD') {
            $answer->getBody()->write(Part::NOTHING_THERE);
        }

        return $answer;
    }
}
