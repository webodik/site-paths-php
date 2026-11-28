<?php

declare(strict_types=1);

// The users Laravel's sign-in knows are the small site's own.
return [
    'providers' => [
        'users' => ['driver' => 'the-small-sites'],
    ],
];
