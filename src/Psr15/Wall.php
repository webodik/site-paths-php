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

    /** @var null|callable(ServerRequestInterface): mixed */
    private readonly mixed $undecided;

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
     * @param null|callable(ServerRequestInterface): mixed $undecided
     *     For a wall with a pattern: answers where the decision could
     *     not be had, since $allow failed, as a page that says to try
     *     again. Left out, such a caller is kept out as one who was not
     *     let in, and the owner of a record is answered that it is not
     *     there. It tells nothing of what is there only where $allow
     *     fails alike for what is there and what is not. Under a part
     *     it would say that the part is kept, and is not taken. Where
     *     it fails or returns no response, the caller is kept out.
     *     Whatever answers, the answer says that no cache may keep it.
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        callable $allow,
        ?string $under = null,
        ?string $match = null,
        ?callable $missing = null,
        ?callable $undecided = null,
    ) {
        $this->part = new Part($under, $match, $allow, static function (Throwable $failed): void {
            error_log('A wall went on without its owner\'s code, which failed: ' . $failed);
        });
        Part::checkUndecided($undecided, $match);
        $this->missing = $missing;
        $this->undecided = $undecided;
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
        if (! $this->part->covers(...$spelled)) {
            return $handler->handle($request);
        }
        $letIn = $this->part->decides($request);
        if ($letIn === true) {
            return $handler->handle($request);
        }
        // A decision that could not be had is answered by the owner's
        // own answer for that, where there is one and it answers.
        $answer = $letIn === null && $this->undecided !== null
            ? $this->answeredBy($this->undecided, 'what answers where a decision could not be had', $request)
            : null;

        // Whoever made the answer, no cache between may keep it.
        return ($answer ?? $this->refuse($request))->withHeader('Cache-Control', Part::KEPT_BY_NO_CACHE);
    }

    /**
     * What a function of the owner's answers with, or nothing where it
     * fails or returns no response, which is reported.
     *
     * @param callable(ServerRequestInterface): mixed $own
     */
    private function answeredBy(callable $own, string $what, ServerRequestInterface $request): ?ResponseInterface
    {
        try {
            $answer = $own($request);
        } catch (Throwable $failed) {
            $this->part->failed($failed);

            return null;
        }
        if ($answer instanceof ResponseInterface) {
            return $answer;
        }
        $this->part->failed(new UnexpectedValueException($what . ' returned no response'));

        return null;
    }

    /** Answers a caller who is kept out, whatever goes wrong in it. */
    private function refuse(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->missing !== null) {
            $answer = $this->answeredBy($this->missing, 'what answers a caller who is kept out', $request);
            if ($answer !== null) {
                return $answer;
            }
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
