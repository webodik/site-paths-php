# site-paths for PHP

Stop your site from telling strangers which private routes exist.

If `/admin/reports` answers "sign in" and a made-up address answers
"not found", anybody can tell that your site has a reports page without
seeing a single report. Asking for a list of names gives the list of
what you have. Scanners do that in the first minutes of an attack, and
what they try next is built on it.
[Why hide whether a route exists?](https://github.com/webodik/toller-web/blob/main/docs/why.md)

This is the wall for PHP: in your server, it answers every path of a
private part alike, there or not, for whoever your own code does not
let in. It is for Laravel, and for PSR-15 (Slim, Mezzio).

No dependencies. Apache-2.0.

## Install

```sh
composer require webodik/site-paths
```

PHP 8.2 or later.

## Quick start

**1. Ask your deployment what it gives away.** The check is one command
for a site written in anything, and needs Node.js where it runs, which
is not on your server. Name the private part and one route in it that
exists, at the address your visitors use:

```sh
npx -p site-paths site-paths-check --url https://staging.shop.example --under /admin --has /admin/reports
```

It asks as a stranger for that route and for made-up names beside it.
If anything tells them apart, it says what and ends with 1.
[What the check asks and what it takes](https://github.com/webodik/toller-web/tree/main/js#the-check).

**2. If it fails, put a wall before your routes.** On Laravel:

```php
// app/Http/Middleware/StaffWall.php
namespace App\Http\Middleware;

use Illuminate\Http\Request;
use SitePaths\Laravel\Wall;

final class StaffWall extends Wall
{
    public function __construct()
    {
        parent::__construct(
            under: '/admin',
            allow: fn (Request $request) => $request->user()?->is_staff === true,
        );
    }
}
```

```php
// bootstrap/app.php
use App\Http\Middleware\StaffWall;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->append(StaffWall::class);
})
```

`allow` is your own decision about who is let in. Whoever is not gets
your site's own page for a missing path, for every path under `/admin`,
so a route that is there and one that is not look the same, and the
request never reaches your routes. Staff go on to your routes as
before.

**3. Run the check again, as your staff as well, and keep it where
your tests run.** It fails when a later change lets an answer tell
again. Asked as a stranger alone it passes where a mistake in `allow`
keeps everybody out, your staff among them, so give it what one of the
staff sends:

```sh
WALL_STAFF="cookie: laravel_session=..." npx -p site-paths@0.1.10 site-paths-check --url https://staging.shop.example --under /admin --has /admin/reports
```

The version is named so that what is given a session of your staff's
is a version you chose, and not whichever is the newest that day. Make
that session for the check alone, on a preview and not on the site
your customers use, and let it run out soon. What the check writes
names the routes you asked it for and says what tells them, so run it
where the log is yours alone to read.

## What a wall keeps

Routes of your application: requests that reach PHP. A file in your
public folder is answered by nginx or Apache before PHP is asked, and
so is a folder there: a wall never sees those requests. Keep what is
private out of the public folder, and do not have a folder in it with
the name of a part. The check asks the deployment as it is, the web
server in front of it too.

## Laravel

A wall is global middleware, which Laravel runs before it looks a route
up. That order is the point. Middleware of a route or of a group, `web`
among them, runs after the route was found, and by then Laravel has
answered by itself where a route is there and not where none is:

- `404` for a path with no route, where a route's own middleware would
  have asked to sign in;
- `405` with the methods a route takes, and `200` to `OPTIONS` with
  the same list.

A wall that is run after a route was found throws, and says why, so
that it is not left there.

**Who is signed in, before a route is found.** Laravel says so only as
it comes to a route: there it gives the request its user, and opens the
session in the `web` group. For a request that asks for its part, a
wall does both before it asks `allow`: `$request->user()` answers as it
does in a controller, and so does `$request->session()`. The session is
read and never written. A caller who is kept out leaves no session and
gets no cookie, and a request outside the part is not touched: your
routes without a session stay without one.

**A caller whom Laravel only remembers** ("remember me"), with no
session left, is kept out until a page outside the part has signed them
in again: signing in writes a session, which a wall does not do. If
your staff are to come straight back to the part that way, open the
session for every request yourself, before the wall, and the wall
leaves the session to you:

```php
// bootstrap/app.php
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;

$session = [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class];
$middleware->append($session);
$middleware->web(remove: $session);
$middleware->append(StaffWall::class);
```

That costs what the first way spares: every request then makes and
saves a session and is answered with a cookie, the ones for machines
and the ones of a scan too, and it does not work where your sessions
wait their turn (`'block' => true`).

**Where your staff sign in** has to be outside the part, or let in by
`allow` for everybody: nobody can sign in at a page they are kept from.

**Laravel finds a route by more than one spelling.** `/admin/users/`,
`/admin/%75sers` and `/index.php/admin/users` all reach the route at
`/admin/users`, and `/admin/%2e%2e/users` reaches a route with a
parameter. A wall keeps each: it reads the path as it was sent and as
Laravel reads it, without the script's name before it.

**A fallback route** (`Route::fallback`) answers a path that has no
route, outside the part. A wall answers with Laravel's page for a
missing one. If the two are to be one, give your fallback's answer as
`missing`.

**With `APP_DEBUG` on,** Laravel's page for an error says where it was
made, and so tells a wall's answer from the router's. That is for your
own machine: check a deployment as it is deployed.

**What your pages publish.** A package that writes your routes into
every page, as Ziggy's `@routes` does, gives the part's routes to
whoever reads the page. Leave them out there: Ziggy takes `except` in
`config/ziggy.php`. A wall keeps what is asked for, and not what the
site publishes of itself.

## PSR-15: Slim and Mezzio

```php
use Psr\Http\Message\ServerRequestInterface;
use SitePaths\Psr15\Wall;

$app->addRoutingMiddleware();
$app->add(new Wall(
    $app->getResponseFactory(),
    under: '/admin',
    allow: fn (ServerRequestInterface $request) => $request->getAttribute('user')?->isStaff() === true,
));
$app->add($sessions);
$errors = $app->addErrorMiddleware(false, true, true);
```

In Slim the middleware that is added last runs first. The wall is added
after the routing middleware, so that it runs before a route is looked
up, and before the middleware that says who is signed in, so that it
runs after it. Slim answers `405` by itself where a route takes
another method, which the wall comes before. A wall that is run after a
route was found, added before the routing middleware or to a group of
routes, throws and says why.

Whoever is kept out gets a plain `404`. To answer with Slim's own page
for a missing path, give it as `missing`:

```php
use Slim\Exception\HttpNotFoundException;

missing: function (ServerRequestInterface $request) use (&$errors) {
    return $errors->handleException($request, new HttpNotFoundException($request));
},
```

Name the part as a visitor asks for it, with whatever the application
is mounted under before it.

## What it hides, and what it does not

A wall hides which routes its part has. It does not hide that a part is
kept: what a caller who is kept out gets says `Cache-Control: private,
no-store` (Laravel writes it as `no-store, private`), so that a cache
between does not give it to whoever asks next, the staff among them,
and your site's own `404` may say otherwise. The check notes that with
a warning and does not fail for it.

If that matters to you, have your site's page for a missing path say
the same of caches. On Laravel:

```php
// bootstrap/app.php
use Symfony\Component\HttpFoundation\Response;

->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->respond(function (Response $response) {
        if ($response->getStatusCode() === 404) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    });
})
```

Your answers to the staff are yours to keep from caches, with
`Cache-Control: private` or `no-store`. A cache in front of the site
that keeps one gives it to whoever asks next, and never asks the wall.

## A record that belongs to somebody

A wall can stand before single records as it stands before a part: an
order, an invoice, a file. It runs your application's own rule for who
may read the record, before the record's route. A caller the rule
turns away gets what your site answers for a record it does not have,
so an order that is another's and a number no order has look the same.

```php
// app/Http/Middleware/OrdersWall.php: single orders, and not the list at /orders
use Illuminate\Http\Request;
use SitePaths\Laravel\Wall;

final class OrdersWall extends Wall
{
    public function __construct()
    {
        parent::__construct(
            match: '~^/orders/[^/]+$~',
            allow: static fn (Request $request): bool =>
                preg_match('~^orders/(\d{1,18})$~D', $request->path(), $order) === 1
                && mayReadOrder($request->user(), $order[1]),
        );
    }
}
```

`mayReadOrder` is the rule your application has for an order, asked
here in one place before every route of one. The wall decides nothing
of its own: a rule that is wrong is wrong here too. On Slim and Mezzio
the rule reads the path from `$request->getUri()->getPath()`.

- **The pattern is for single records.** `under: '/orders'` with this
  rule would keep everybody from the list at `/orders` as well.
- **The rule is asked of every spelling, and of what lies below a
  record.** `/orders/17/`, `/index.php/orders/17` and
  `/orders/17/items` all come to it, and Laravel finds the order by
  the first two. Read the path as your routes do, with
  `$request->path()`, and have the rule say yes only to an order's own
  address: whatever else comes to it is then kept from everybody, the
  order's owner too. A site with routes below a record, such as
  `/orders/17/items`, has the rule read those as well.
  The pattern takes a number of at most eighteen digits:
  a longer one is one that a store refuses with an
  error, at every request.
- **Have the rule say no where there is no record, and where nobody
  is signed in.** A rule that compares the owner of an order that is
  not there with a caller who is not signed in compares nothing with
  nothing, and says yes. The check finds it where the two answers
  differ: a stranger is then answered by your route at a number no
  order has, and by the wall at an order.
- **It asks your store at every request for a record,** let in or not.
  Ask whether this caller has a record of that number, in one question
  over an index of both, and not whose the record is: then an order
  that is another's and a number no order has go the same way through
  the store. Asked whose it is, PostgreSQL answered another's order
  three millionths of a second later, which showed in forty thousand
  answers of each; asked the first way, nothing showed
  ([measured](https://github.com/webodik/toller-web/blob/main/docs/public-routes.md#a-record-that-belongs-to-somebody)).
  The check sees a fifth of a millisecond.
- **A rule that fails is a no, unless you say otherwise.** A rule
  that throws keeps the caller out, the record's owner among them:
  while your store is down, an owner is answered as for a record that
  is not there. `undecided` is your answer for that in its place, a
  page that says to try again:

  ```php
  // On Laravel. For PSR-15, a response of your framework's with the same.
  undecided: static fn (): Response => new Response('Try again in a moment', 503),
  ```

  It tells nothing of which records there are only where the rule
  fails alike for a record that is there and one that is not, as a
  rule does that asks the store one thing by the caller and the
  number. A rule that fails for some records and not for others says
  by that answer which they are. And where such a wall stands inside
  a part that another wall keeps, have the part's wall asked first, so
  that a stranger is kept out of the part before this rule is asked.
- **Whoever is signed out is answered as for a record that is not
  there,** and is not sent to sign in: an answer that says "sign in"
  at an order's address says that the order is there.
- **A number in a request's body is not in its path.** The wall reads
  paths. Run the same rule where the body is read.
- **A list is your code's.** What `/orders` shows to whom is not the
  wall's to decide.

The check holds a record against a number that no record has, which
you name, and is told what the record says:
[the check, for a record](https://github.com/webodik/toller-web/tree/main/js#the-check).

**What else a route for everybody gives away** is asked by the same
check, of a site in any language: a form that says who has an account,
the staff's password being taken where everybody signs in, and text
that is answered with a fault. What mends each, a field the form does
not declare, and what a public route's connection may read, are in
[What a route for everybody gives away](https://github.com/webodik/toller-web/blob/main/docs/public-routes.md).

## Options

| Option | |
| --- | --- |
| `under` | The start of the part, as a visitor asks for it: the path itself and everything below it, however a request spells it. `/` is the whole site |
| `match` | A pattern for the paths that are kept, in place of `under`, as `preg_match` takes one: `'~^/(en\|de)/admin(/\|$)~'` for a part under each language. It is tried in either case, as a path is read. A path the pattern cannot be tried on is kept |
| `allow` | Your decision, given the request. Only `true` lets a caller in: anything else keeps the caller out, and so does whatever goes wrong in it, a mistake such as a class that was not imported too. What went wrong is reported: on Laravel as Laravel reports any failure, for PSR-15 to PHP's log. It is not cut short, so give what it asks a time limit of its own |
| `missing` | What answers a caller who is kept out: given the request, it returns a response. It is not your site: nothing that is kept out is passed on to it. Where it fails or returns no response, the wall answers as it does without it: Laravel's own page for a missing path, or for PSR-15 a plain `404`. What went wrong is reported as for `allow` |
| `undecided` | For a wall with `match`: what answers where your decision could not be had, since `allow` failed, as a page that says to try again (`503`): given the request, it returns a response. Left out, such a caller is kept out as any other. Under a part it is refused: there it would say that the part is kept. Where it fails or returns no response, the caller is kept out. Whatever answers, no cache may keep it |

A wall cannot be made with no part or two, with a start or a pattern
that names nothing, or with no `allow`: a wall that keeps nothing, or
everything by a setting that was not made, is not one to find out
about later.

## How a path is read

A wall keeps a path that stands in its part at any point as it is read,
segment by segment, and not only where it ends: `/admin/../users` is
kept by a wall under `/admin`, since a server that does not resolve
dots finds a route by it. Escapes are decoded, a backslash or a doubled
slash is one slash, what follows a semicolon in a segment is left out,
and the letters A to Z are made small. A path of more than 64 segments
is kept by every wall. `SitePaths\Paths::plain()` gives a path as it is
read.

The reading is held to two lists that the walls for every language
share, in [`tests/vectors`](tests/vectors): how a path reads however it
is spelled, and which paths a wall keeps. They are copies of
[the lists beside the other walls](https://github.com/webodik/toller-web/tree/main/vectors).

## What it costs

A wall reads the path of every request, and for a request outside its
part that is all it does. Measured on PHP 8.5 on an Apple M4 Max, in
millionths of a second, with a site behind that does nothing, so that
the time is the wall's own:

| A request | PSR-15 | Laravel |
| --- | --- | --- |
| outside the part | 1.1 µs | 0.9 µs |
| in the part, from the staff, who are let in | 1.1 µs | 65 µs |
| in the part, from a caller who is kept out | 2.8 µs | 138 µs |
| with a path of 8 KB of escapes | 13 µs | |
| with a path of 64 long segments | 12 µs | |

The last two are the addresses that cost a wall the most. It reads no
path further than 64 segments, so a longer one costs no more. On Laravel the time for a request
that asks for the part is mostly Laravel's: for the staff the wall
reads the session that Laravel reads again in its turn, and whoever is
kept out is answered with the page Laravel makes for a missing path.

To measure it on your machine, in a copy of this repository:

```sh
composer install && composer install -d sites/laravel
php bench/run.php
```

Every commit is measured against the last release, both on the same
machine in the same run, and one that is slower fails, so that none
such is tagged (`bench/compare.js`).

## What it was tried on

PHP 8.2 to 8.6 for the package by itself. Before Laravel 12 and 13 on
PHP 8.2 to 8.6 and Slim 4 on PHP 8.2 to 8.5, where Slim installs, each
behind PHP's own web server and asked by the check as a stranger, a
customer and the staff: without the wall the check fails, with it the
check passes. On Laravel the staff sign in with Laravel's own sign-in,
to its own session. In the worker of Laravel Octane, which stays up
from one request to the next, the staff and a stranger were answered
in turn two hundred times, and each as they should be: that was
Octane's own worker with the stand-in for a server that Octane ships,
and no server of Octane's itself. It was not put behind nginx, Apache
or a CDN here, and not before Symfony or Mezzio.

## The other walls, and being told

The walls for JavaScript, Python, Ruby and Rust, and the check, are in
[toller-web](https://github.com/webodik/toller-web); the wall for Go is
[site-paths-go](https://github.com/webodik/site-paths-go). Being told
who came asking is the JavaScript package's hand-off, and is not here.

## Tests

```sh
composer install && composer test                  # the reading, and the wall for PSR-15
composer install -d sites/slim && composer install -d sites/laravel
vendor/bin/phpunit -c sites                        # each small site behind PHP's own server
```

That much fetches nothing but the packages Composer names. With the
check named, each site is asked by it as well, which needs Node.js:

```sh
SITE_PATHS_CHECK="npx --yes --package site-paths@0.1.10 site-paths-check" vendor/bin/phpunit -c sites
```

## Changes

**v0.1.4.** A wall with a pattern may be given an answer for a
decision that could not be had (`undecided`): where `allow` fails, it
is given in place of the answer that nothing is there, so that the
owner of a record is not told that it is gone while the store is down.
It is kept by no cache. Left out, a wall does as it did. The README
says how a rule for a record asks its store, and where to read what
else a route for everybody gives away.

**v0.1.3.** A wall's pattern is tried in either case. A path is read in
small letters, so a pattern with a capital letter in it fitted nothing,
and its wall kept nothing: if a pattern of yours has one, update. A
wall that names its part with `under` was never so. The README says
how a wall stands before single records, such as an order by its
number, with your application's own rule for who may read one.

**v0.1.2.** A wall takes a little less of a request. Nothing that a
wall keeps or answers has changed.

**v0.1.1.** A pattern that names nothing, such as `'~~'`, is refused
when the wall is made. A `missing` that returns what is no response is
reported.

## License

Apache-2.0: see `LICENSE`.
