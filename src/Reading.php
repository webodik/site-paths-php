<?php

declare(strict_types=1);

namespace SitePaths;

/**
 * A path as it was read.
 *
 * @internal
 */
final class Reading
{
    /**
     * @param string $plain The path's plain form.
     * @param list<string> $stood Every place the path stands at on the
     *     way there, each the plain form of a start of it, and its plain
     *     form last. A server that does not resolve dots finds a route
     *     by the path as it is written, so /admin/../users stands in
     *     /admin to that server though its plain form is /users.
     * @param bool $deep Whether the path has more segments than are read.
     */
    public function __construct(
        public readonly string $plain,
        public readonly array $stood,
        public readonly bool $deep,
    ) {
    }
}
