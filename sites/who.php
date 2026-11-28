<?php

declare(strict_types=1);

// Who a caller of a small site is, and what a route of the staff's
// answers each kind of caller with.

/** What the staff and a customer send, where a site reads it from the cookie as it is. */
const STAFF = 'session=of-the-staff';
const CUSTOMER = 'session=of-a-customer';

/** `staff`, `customer` or null for what a request's cookie header says. */
function who(?string $cookie): ?string
{
    return match ($cookie) {
        STAFF => 'staff',
        CUSTOMER => 'customer',
        default => null,
    };
}

/** The status of what a route of the staff's answers: rows for the staff, and no for anybody else. */
function staff_status(?string $who): int
{
    return match ($who) {
        'staff' => 200,
        'customer' => 403,
        default => 401,
    };
}
