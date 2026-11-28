<?php

declare(strict_types=1);

// What this site sets of Laravel's session, beside Laravel's own
// settings. `SESSION_BLOCK=true` has a request wait for the one before
// it of the same session.
return [
    'block' => filter_var(env('SESSION_BLOCK', false), FILTER_VALIDATE_BOOL),
];
