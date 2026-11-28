<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use RuntimeException;
use SitePaths\Laravel\Wall;

/**
 * Keeps what is under /admin from whoever did not sign in as the staff.
 *
 * `ALLOW=session` has the decision read the session in place of the
 * user, and `ALLOW=failing` has it fail. `MISSING=own` has a page of
 * the owner's answer whoever is kept out, `MISSING=failing` one that
 * fails, and `MISSING=none` one that is no response; otherwise
 * Laravel's own does.
 */
final class StaffWall extends Wall
{
    public function __construct()
    {
        parent::__construct(
            under: '/admin',
            allow: match (getenv('ALLOW')) {
                'session' => static fn (Request $request): bool => $request->session()->get('signed in as') === 'staff',
                'failing' => static fn () => throw new RuntimeException('the list of the staff could not be read'),
                default => static fn (Request $request): bool => $request->user()?->is_staff === true,
            },
            missing: match (getenv('MISSING')) {
                'own' => static fn () => response('nothing here', 404, ['Cache-Control' => 'public, max-age=60']),
                'failing' => static fn () => throw new RuntimeException('the page could not be made'),
                'none' => static fn (): string => 'nothing here',
                default => null,
            },
        );
    }
}
