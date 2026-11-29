<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use SitePaths\Laravel\Wall;

/**
 * Keeps a single order from whoever may not read it, by the site's own
 * rule for whose an order is. The list at /orders is not kept.
 */
final class OrdersWall extends Wall
{
    public function __construct()
    {
        parent::__construct(
            match: SINGLE_ORDERS,
            // The path as Laravel's routes read it.
            allow: static fn (Request $request): bool => may_read_order(who_signed_in($request->user()?->getAuthIdentifier()), '/' . $request->path()),
        );
    }
}
