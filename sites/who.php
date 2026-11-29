<?php

declare(strict_types=1);

// Who a caller of a small site is, and what the site answers each kind
// of caller with: at a route of the staff's, and at an order, of which
// each of two customers has one.

/** What the staff and two customers send, where a site reads it from the cookie as it is. */
const STAFF = 'session=of-the-staff';
const CUSTOMER = 'session=of-a-customer';
const OTHER = 'session=of-another-customer';

/** An order of each customer's: whose it is, and what its page says. */
const ORDERS = ['17' => ['customer', 'A-1042'], '18' => ['another', 'B-2001']];

/** Numbers that no order has. */
const NO_ORDERS = ['/orders/990001', '/orders/990002'];

/** Single orders, and not the list at /orders. */
const SINGLE_ORDERS = '~^/orders/[^/]+$~';

/** `staff`, `customer`, `another` or null for what a request's cookie header says. */
function who(?string $cookie): ?string
{
    return match ($cookie) {
        STAFF => 'staff',
        CUSTOMER => 'customer',
        OTHER => 'another',
        default => null,
    };
}

/**
 * What an order's page answers, or null where no order has the number.
 * The weak spot of the small sites: it asks whether somebody is signed
 * in, and not whose the order is.
 *
 * @return array{int, string}|null
 */
function order_for(?string $who, string $number): ?array
{
    if (! array_key_exists($number, ORDERS)) {
        return null;
    }

    return $who === null ? [401, 'sign in'] : [200, 'order ' . ORDERS[$number][1]];
}

/**
 * The site's rule for a single order: its owner reads it, and the
 * staff. `$path` is the path as the order's route reads it. The rule
 * says yes only to an order's own address, so that whatever else is
 * asked for is kept from whoever may not read the order.
 */
function may_read_order(?string $who, string $path): bool
{
    // A site that is told its store is down cannot say whose an order
    // is.
    if (getenv('STORE') === 'down') {
        throw new RuntimeException('the store is down');
    }
    if (preg_match('~^/orders/(\d+)$~D', $path, $found) !== 1 || ! array_key_exists($found[1], ORDERS)) {
        return false;
    }

    return in_array($who, ['staff', ORDERS[$found[1]][0]], true);
}

/** Who a user of the site on Laravel is, by the number its sign-in knows the user by. */
function who_signed_in(mixed $id): ?string
{
    return match ((int) $id) {
        1 => 'staff',
        2 => 'customer',
        3 => 'another',
        default => null,
    };
}

/** The status of what a route of the staff's answers: rows for the staff, and no for anybody else. */
function staff_status(?string $who): int
{
    return match ($who) {
        'staff' => 200,
        'customer', 'another' => 403,
        default => 401,
    };
}
