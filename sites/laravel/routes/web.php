<?php

declare(strict_types=1);

use App\Http\Middleware\StaffWall;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

require_once __DIR__ . '/../../who.php';

Route::get('/', static fn () => 'the shop');
Route::get('/account', static fn (Request $request) => $request->user() === null ? response('sign in', 401) : 'your account');
// The site's sign-in, as small as one can be: whoever asks is who they
// say, signed in by Laravel and remembered by it.
Route::get('/sign-in/{who}', static function (Request $request, string $who) {
    Auth::loginUsingId(match ($who) {
        'staff' => 1,
        'another' => 3,
        default => 2,
    }, remember: true);
    $request->session()->put('signed in as', $who);

    return 'signed in';
});

$staff = static function (Request $request) {
    $user = $request->user();
    $status = staff_status(match (true) {
        $user === null => null,
        $user->is_staff => 'staff',
        default => 'customer',
    });

    return response($status === 200 ? 'rows' : 'no', $status);
};
// `WALL=route` stands the wall where it does not belong: on the routes
// themselves, which Laravel runs after it has found one.
Route::middleware(getenv('WALL') === 'route' ? [StaffWall::class] : [])->group(static function () use ($staff): void {
    Route::get('/admin/users', $staff);
    Route::get('/admin/export.csv', $staff);
    Route::get('/admin/{tenant}/users', $staff);
});

Route::get('/orders', static fn (Request $request) => $request->user() === null ? response('sign in', 401) : 'your orders');
Route::get('/orders/{number}', static function (Request $request, string $number) {
    $found = order_for(who_signed_in($request->user()?->getAuthIdentifier()), $number) ?? abort(404);

    return response($found[1], $found[0]);
});
