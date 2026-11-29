<?php

declare(strict_types=1);

// A small site on Slim: a page, an account, routes for the staff, one
// of them with a parameter, and each customer's order. `WALL=on` stands
// a wall before the staff's routes and one before single orders.

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SitePaths\Psr15\Wall;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../../who.php';

$caller = static fn (ServerRequestInterface $request): ?string => who($request->getHeaderLine('Cookie'));
$said = static function (ResponseInterface $response, string $body, int $status = 200): ResponseInterface {
    $response->getBody()->write($body);

    return $response->withStatus($status);
};

$app = AppFactory::create();
$wall = new Wall(
    $app->getResponseFactory(),
    under: '/admin',
    allow: static fn (ServerRequestInterface $request): bool => $caller($request) === 'staff',
    // The page Slim itself answers with for a path it does not have.
    missing: static function (ServerRequestInterface $request) use (&$errors): ResponseInterface {
        return $errors->handleException($request, new HttpNotFoundException($request));
    },
);
// The middleware that is added last runs first: Slim's page for an
// error, then the wall, then the routes. `WALL=route` stands the wall
// where it does not belong, behind the routes' lookup.
if (getenv('WALL') === 'route') {
    $app->add($wall);
}
$app->addRoutingMiddleware();
if (getenv('WALL') === 'on') {
    $app->add($wall);
    // Single orders, by the site's rule for whose an order is.
    $app->add(new Wall(
        $app->getResponseFactory(),
        match: SINGLE_ORDERS,
        allow: static fn (ServerRequestInterface $request): bool => may_read_order($caller($request), $request->getUri()->getPath()),
        missing: static function (ServerRequestInterface $request) use (&$errors): ResponseInterface {
            return $errors->handleException($request, new HttpNotFoundException($request));
        },
        // Where the rule could not be asked: to try again.
        undecided: static function () use ($app): ResponseInterface {
            $answer = $app->getResponseFactory()->createResponse(503);
            $answer->getBody()->write('try again in a moment');

            return $answer;
        },
    ));
}
$errors = $app->addErrorMiddleware(false, true, true);

$app->get('/', static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $said($response, 'the shop'));
$app->get('/account', static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $caller($request) === null ? $said($response, 'sign in', 401) : $said($response, 'your account'));
$staff = static function (ServerRequestInterface $request, ResponseInterface $response) use ($caller, $said): ResponseInterface {
    $status = staff_status($caller($request));

    return $said($response, $status === 200 ? 'rows' : 'no', $status);
};
$app->get('/admin/users', $staff);
$app->get('/admin/export.csv', $staff);
$app->get('/admin/{tenant}/users', $staff);
$app->get('/orders', static fn (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface => $caller($request) === null ? $said($response, 'sign in', 401) : $said($response, 'your orders'));
$app->get('/orders/{number}', static function (ServerRequestInterface $request, ResponseInterface $response, array $named) use ($caller, $said): ResponseInterface {
    $found = order_for($caller($request), $named['number']) ?? throw new HttpNotFoundException($request);

    return $said($response, $found[1], $found[0]);
});

$app->run();
