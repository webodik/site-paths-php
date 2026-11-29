<?php

declare(strict_types=1);

// A small site on Laravel: a page, an account, Laravel's own sign-in,
// routes for the staff, one of them with a parameter, and each
// customer's order. `WALL=on` stands a wall before the staff's routes
// and one before single orders; anything else runs it with none there,
// as Laravel is installed.

use App\Auth\Users;
use App\Http\Middleware\OrdersWall;
use App\Http\Middleware\StaffWall;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__ . '/../../who.php';

$app = Application::configure(basePath: dirname(__DIR__))
    // `/up` is a route that keeps no session, as one for a machine does.
    ->withRouting(web: __DIR__ . '/../routes/web.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        if (getenv('SESSION') === 'global') {
            // A site may open its session for every request itself,
            // before the wall, which then leaves the session to it.
            $session = [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class];
            $middleware->append($session);
            $middleware->web(remove: $session);
        }
        if (getenv('WALL') === 'on') {
            $middleware->append(StaffWall::class);
            $middleware->append(OrdersWall::class);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The site's page for a path it does not have says of caches
        // what a wall says, so that nothing in the answer tells that a
        // part is kept.
        $exceptions->respond(static function (Response $response): Response {
            if ($response->getStatusCode() === 404) {
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        });
    })
    ->booted(static function (): void {
        Auth::provider('the-small-sites', static fn (): Users => new Users());
    })
    ->create();

// What the site writes as it runs, sessions among it, goes where
// whoever runs it says.
$app->useStoragePath(getenv('SITE_STORAGE') ?: dirname(__DIR__) . '/storage');

return $app;
