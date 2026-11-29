<?php

declare(strict_types=1);

namespace SitePaths\Laravel;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use LogicException;
use SitePaths\Part;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use UnexpectedValueException;

/**
 * A wall for Laravel: global middleware, which Laravel runs before it
 * looks a route up.
 *
 *     // app/Http/Middleware/StaffWall.php
 *     final class StaffWall extends \SitePaths\Laravel\Wall
 *     {
 *         public function __construct()
 *         {
 *             parent::__construct(under: '/admin', allow: fn (Request $request) => $request->user()?->is_staff === true);
 *         }
 *     }
 *
 *     // bootstrap/app.php
 *     ->withMiddleware(fn (Middleware $middleware) => $middleware->append(StaffWall::class))
 *
 * Middleware of a route or of a group, `web` among them, runs after the
 * route was found, where Laravel has answered already for a path with
 * no route and for a method a route does not take. A wall that is run
 * there says so and does not answer.
 *
 * Laravel says who is signed in only as it comes to a route. For a
 * request that asks for its part a wall has the request know its user,
 * and reads the session that the caller's cookie names. It reads that
 * session and never writes it: no session is made or kept for a caller
 * who is kept out, and none is touched for a request outside the part.
 */
class Wall
{
    private readonly Part $part;

    /** @var null|callable(Request): mixed */
    private readonly mixed $missing;

    /** @var null|callable(Request): mixed */
    private readonly mixed $undecided;

    /**
     * @param callable(Request): mixed $allow The site's own decision:
     *     given the request, it answers true for a caller who is let
     *     in. Anything else, and whatever goes wrong in it, mean that
     *     the caller is not; what went wrong is reported as Laravel
     *     reports any failure. It is not cut short: give what it asks
     *     a time of its own to answer in.
     * @param ?string $under The start of the part, as a visitor asks
     *     for it: the path itself and everything below it, however a
     *     request spells it.
     * @param ?string $match A pattern for the paths that are kept, in
     *     place of $under, as preg_match takes one.
     * @param null|callable(Request): mixed $missing Answers a caller
     *     who is kept out: given the request, it returns a response.
     *     Left out, and where it fails or returns none, the site's own
     *     page for a path it does not have is answered, as Laravel
     *     makes it.
     * @param null|callable(Request): mixed $undecided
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
        callable $allow,
        ?string $under = null,
        ?string $match = null,
        ?callable $missing = null,
        ?callable $undecided = null,
    ) {
        $this->part = new Part($under, $match, $allow, static function (Throwable $failed): void {
            Container::getInstance()->make(ExceptionHandler::class)->report($failed);
        });
        Part::checkUndecided($undecided, $match);
        $this->missing = $missing;
        $this->undecided = $undecided;
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->route() !== null) {
            throw new LogicException(
                'A wall was run after a route was found, as middleware of a route or of a group. There Laravel has '
                . 'answered already for a path with no route, which tells a route that is there from a name that is not. '
                . 'Add the wall to the global middleware.'
            );
        }
        // A request's path as it was sent, and without the start of it
        // that an application in a folder of a site is reached under:
        // its owner may name a part from the top of the site or from
        // where the application is.
        $spelled = [explode('?', $request->getRequestUri(), 2)[0], $request->getPathInfo()];
        $sent = Part::sent((string) $request->server->get('REQUEST_URI', ''));
        if ($sent !== null) {
            $spelled[] = $sent;
        }
        if (! $this->part->covers(...$spelled)) {
            return $next($request);
        }
        $this->knowsWhoIsSignedIn($request);
        $letIn = $this->part->decides($request);
        if ($letIn === true) {
            return $next($request);
        }
        // A decision that could not be had is answered by the owner's
        // own answer for that, where there is one and it answers.
        $answer = $letIn === null && $this->undecided !== null
            ? $this->answeredBy($this->undecided, 'what answers where a decision could not be had', $request)
            : null;
        $answer ??= $this->refuse($request);
        // Whoever made the answer, no cache between may keep it.
        $answer->headers->set('Cache-Control', Part::KEPT_BY_NO_CACHE);

        return $answer;
    }

    /**
     * Has a request say who is signed in, before Laravel has come to
     * it: the request is given its user, which Laravel gives it as it
     * passes the request to the router, and the session that the
     * caller's cookie names is read, which Laravel opens in the `web`
     * group. Where the session was opened already, by global middleware
     * of the site's own, it is left as it is.
     */
    private function knowsWhoIsSignedIn(Request $request): void
    {
        $app = Container::getInstance();
        try {
            if ($app->bound('auth')) {
                $request->setUserResolver(static fn (?string $guard = null): mixed => ($app->make('auth')->userResolver())($guard));
            }
            if ($request->hasSession() || ! $app->bound('session')) {
                return;
            }
            $session = $app->make('session')->driver();
            $request->setLaravelSession($session);
            // The cookie is read as Laravel's own middleware reads it,
            // on a copy of the request: the request itself is left for
            // that middleware to read in its turn.
            $copy = $request->duplicate();
            $app->make(EncryptCookies::class)->handle($copy, static fn (): Response => new Response());
            $named = $copy->cookies->get($session->getName());
            if (is_string($named) && $named !== '') {
                // Read, and neither saved nor answered with a cookie:
                // a caller who is let in has it opened again in its
                // turn, and one who is kept out leaves no trace.
                $session->setId($named);
                $session->setRequestOnHandler($copy);
                $session->start();
            }
        } catch (Throwable $failed) {
            // Nobody is signed in where the sign-in cannot be read.
            $this->part->failed($failed);
        }
    }

    /** Answers a caller who is kept out, whatever goes wrong in it. */
    /**
     * What a function of the owner's answers with, or nothing where it
     * fails or returns no response, which is reported.
     *
     * @param callable(Request): mixed $own
     */
    private function answeredBy(callable $own, string $what, Request $request): ?Response
    {
        try {
            $answer = $own($request);
        } catch (Throwable $failed) {
            $this->part->failed($failed);

            return null;
        }
        if ($answer instanceof Response) {
            return $answer;
        }
        $this->part->failed(new UnexpectedValueException($what . ' returned no response'));

        return null;
    }

    private function refuse(Request $request): Response
    {
        if ($this->missing !== null) {
            $answer = $this->answeredBy($this->missing, 'what answers a caller who is kept out', $request);
            if ($answer !== null) {
                return $answer;
            }
        }

        // The page Laravel itself makes where no route is found.
        return Container::getInstance()->make(ExceptionHandler::class)->render($request, new NotFoundHttpException());
    }
}
