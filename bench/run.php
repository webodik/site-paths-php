<?php

declare(strict_types=1);

// Measures what the package takes of a request, so that a site is not
// made slower by it and a version is not slower than the one before.
//
//     composer install && composer install --working-dir sites/laravel
//     php bench/run.php
//
// It measures the package it is beside, by what the package gives a
// site and by nothing inside it, so that a copy of this folder beside
// an earlier version measures that one (compare.js).
//
// The site behind a wall does nothing here: the time is the package's
// own, and on Laravel it is Laravel's as well where the wall asks
// Laravel who is signed in or for its page. Each case is run in batches
// of about ten milliseconds, and the quickest batch is the time:
// whatever else the machine does makes a batch slower and none quicker.
// It writes nanoseconds for one request.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SitePaths\Laravel\Wall as LaravelWall;
use SitePaths\Psr15\Wall as Psr15Wall;
use Symfony\Component\HttpFoundation\Response;

const BATCH = 10_000_000;
const BATCHES = 20;
const QUERY = 'page=2';

$package = dirname(__DIR__);
$laravel = "$package/sites/laravel";
foreach ([$package, $laravel] as $installed) {
    if (! is_file("$installed/vendor/autoload.php")) {
        fwrite(STDERR, "Nothing is installed in $installed: run `composer install` there.\n");
        exit(1);
    }
}
// The package's own installation first, so that the package is the one
// beside this folder; Laravel's brings Laravel.
require "$package/vendor/autoload.php";
require "$laravel/vendor/autoload.php";

// The requests a wall under /admin is asked. Two are written to cost a
// wall the most that an address can: escapes from end to end, and as
// many segments as a path is read to, each a long one.
$asked = [
    'outside the part' => '/products/42',
    'let in' => '/admin/reports',
    'kept out' => '/admin/reports',
    'outside, 8 KB of escapes' => '/' . str_repeat('%41', 2700),
    'outside, 64 long segments' => str_repeat('/abcdefghijklmnopqrstuvwxyz012345', 64),
];

/** How long a number of calls take. */
function took(Closure $once, int $times): int
{
    $start = hrtime(true);
    for ($at = 0; $at < $times; $at++) {
        $once();
    }

    return hrtime(true) - $start;
}

/** Nanoseconds for one call, by the quickest of the batches. */
function measured(Closure $once): int
{
    $times = 1;
    while (took($once, $times) < BATCH) {
        $times *= 2;
    }
    $quickest = PHP_INT_MAX;
    for ($at = 0; $at < BATCHES; $at++) {
        $quickest = min($quickest, took($once, $times));
    }

    return (int) round($quickest / $times);
}

/**
 * Says that a case asked what its name says, by how often its request
 * came to the site: only whoever is kept out does not come there.
 */
function asked_as_named(string $name, int $reached): void
{
    if (($reached === 0) !== str_ends_with($name, 'kept out')) {
        fwrite(STDERR, "$name: the request came to the site $reached times\n");
        exit(1);
    }
}

$cases = [];

// The wall for PSR-15, asked as Slim asks its middleware.
$responses = new Psr17Factory();
$theSite = new class ($responses->createResponse()) implements RequestHandlerInterface {
    public int $reached = 0;

    public function __construct(private readonly ResponseInterface $answer)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->reached++;

        return $this->answer;
    }
};
foreach ($asked as $name => $path) {
    $wall = new Psr15Wall($responses, under: '/admin', allow: static fn (): bool => $name === 'let in');
    $request = new ServerRequest('GET', "http://shop.example$path?" . QUERY, ['Host' => 'shop.example'], null, '1.1', ['REQUEST_URI' => "$path?" . QUERY]);
    $theSite->reached = 0;
    $cases["psr-15: $name"] = measured(static fn () => $wall->process($request, $theSite));
    asked_as_named($name, $theSite->reached);
}

// The wall for Laravel, asked as Laravel asks its global middleware, in
// the small site that the tests put it before. The one who is let in
// has signed in as the staff: the wall reads that session, as it does
// for whoever sends a session's cookie.
$writes = sys_get_temp_dir() . '/bench-' . bin2hex(random_bytes(6));
foreach (['framework/sessions', 'framework/views', 'framework/cache/data', 'logs'] as $folder) {
    mkdir("$writes/$folder", recursive: true);
}
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($writes)));
$told = [
    'SITE_STORAGE' => $writes,
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'LOG_CHANNEL' => 'stderr',
    'SESSION_DRIVER' => 'file',
    'APP_SERVICES_CACHE' => "$writes/services.php",
    'APP_PACKAGES_CACHE' => "$writes/packages.php",
];
foreach ($told as $setting => $value) {
    putenv("$setting=$value");
}
$app = require "$laravel/bootstrap/app.php";
$kernel = $app->make(Kernel::class);
$signedIn = [];
foreach ($kernel->handle(Request::create('/sign-in/staff'))->headers->getCookies() as $cookie) {
    $signedIn[$cookie->getName()] = $cookie->getValue();
}
$theSites = new Response('');
$reached = 0;
$next = static function () use ($theSites, &$reached): Response {
    $reached++;

    return $theSites;
};
foreach (['outside the part', 'let in', 'kept out'] as $name) {
    $wall = new LaravelWall(under: '/admin', allow: static fn (Request $request): bool => $request->user()?->is_staff === true);
    $request = Request::create("$asked[$name]?" . QUERY, 'GET', cookies: $name === 'let in' ? $signedIn : []);
    $reached = 0;
    $cases["laravel: $name"] = measured($name === 'outside the part'
        ? static fn () => $wall->handle($request, $next)
        : static function () use ($app, $wall, $request, $next): void {
            // A request comes once: nobody is known to be signed in
            // before it, and the session holds nothing of the request
            // before. A server that stays up between requests clears
            // both as this does, and any other starts anew.
            $app->make('auth')->forgetGuards();
            $app->make('session')->driver()->flush();
            $wall->handle(clone $request, $next);
        });
    asked_as_named($name, $reached);
}

echo json_encode(['runtime' => 'PHP ' . PHP_VERSION, 'cases' => $cases], JSON_THROW_ON_ERROR), "\n";
