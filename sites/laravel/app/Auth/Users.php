<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;

/**
 * The users of the small site, in place of a table of them: the first
 * is of the staff, the second a customer and the third another
 * customer. Laravel's own sign-in asks it who a session's or a
 * remembered caller's user is.
 */
final class Users implements UserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        $id = (int) $identifier;

        return in_array($id, [1, 2, 3], true)
            ? new GenericUser(['id' => $id, 'is_staff' => $id === 1, 'password' => '', 'remember_token' => "remembered-$id"])
            : null;
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?Authenticatable
    {
        $user = $this->retrieveById($identifier);

        return $user !== null && hash_equals($user->getRememberToken(), (string) $token) ? $user : null;
    }

    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): void
    {
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        return null;
    }

    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        return false;
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
    }
}
