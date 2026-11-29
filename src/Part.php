<?php

declare(strict_types=1);

namespace SitePaths;

use InvalidArgumentException;
use Throwable;

/**
 * The part of a site that a wall keeps, and the site's own decision of
 * who is let into it.
 *
 * @internal
 */
final class Part
{
    /**
     * What every answer to a caller who is kept out says of caches,
     * whoever made the answer: no cache between may keep it. It would
     * be given to whoever asks next, the staff among them.
     */
    public const KEPT_BY_NO_CACHE = 'private, no-store';

    /** The wall's own answer for a caller who is kept out. */
    public const NOTHING_THERE = "Not Found\n";

    /** The plain form of the start, without the slash it may end with, and with it. */
    private readonly ?string $base;

    private readonly ?string $below;

    /**
     * The pattern as it is tried: in either case. A path is read in
     * small letters, so a pattern with a capital would fit nothing as
     * it is written, and its wall would keep nothing.
     */
    private readonly ?string $tried;

    /** @var callable(mixed): mixed */
    private readonly mixed $allow;

    /** @var callable(Throwable): void */
    private readonly mixed $report;

    /**
     * @param ?string $under The start of the part: the path itself and
     *     everything below it, however a request spells it. `/` is the
     *     whole of a site.
     * @param ?string $match A pattern for the paths that are kept, in
     *     its place, as preg_match takes one. It is tried on every
     *     place a path stands at, in its plain form and in either case.
     * @param callable(mixed): mixed $allow The site's own decision.
     * @param callable(Throwable): void $report Is told what went wrong
     *     in the owner's code, where the wall goes on without it.
     */
    public function __construct(?string $under, ?string $match, callable $allow, callable $report)
    {
        if (($under === null) === ($match === null)) {
            throw new InvalidArgumentException('a wall keeps what is under a path, or what fits a pattern');
        }
        // A setting that was read from nowhere is an empty one, and
        // would keep the whole of a site.
        if ($under !== null && trim($under) === '') {
            throw new InvalidArgumentException('the start of a wall\'s part names nothing: the whole of a site is `/`');
        }
        if ($match !== null && @preg_match($match, '') === false) {
            throw new InvalidArgumentException('the pattern of a wall is one that preg_match takes, with its delimiters');
        }
        // An empty pattern fits every path, and is what a setting that
        // was read from nowhere gives.
        if ($match !== null && self::body($match) === '') {
            throw new InvalidArgumentException('the pattern of a wall names nothing: the whole of a site is under `/`');
        }
        $this->tried = $match === null ? null : $match . 'i';
        $this->base = $under === null ? null : rtrim(Paths::plain($under), '/');
        $this->below = $under === null ? null : $this->base . '/';
        $this->allow = $allow;
        $this->report = $report;
    }

    /**
     * Whether a request is in the part: its path stands there at some
     * point, in some spelling of it, or is deeper than a path is read.
     * Mostly the spellings are one, and it is read once.
     */
    public function covers(string ...$spellings): bool
    {
        foreach (array_unique($spellings) as $spelled) {
            $read = Paths::read($spelled, false);
            if ($read->deep) {
                return true;
            }
            foreach ($read->stood as $place) {
                if ($this->holds($place)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Asks the site's own decision. Only true lets a caller in:
     * anything else, and whatever goes wrong in it, keeps the caller
     * out. What went wrong is reported, so that a mistake in the
     * decision does not keep the staff out unseen.
     */
    public function allows(mixed $request): bool
    {
        return $this->decides($request) === true;
    }

    /**
     * What the site's own decision came to: true for a caller who is
     * let in, false for one who is not, and null where it could not be
     * had, since it failed. What went wrong is reported.
     */
    public function decides(mixed $request): ?bool
    {
        try {
            return ($this->allow)($request) === true;
        } catch (Throwable $failed) {
            $this->failed($failed);

            return null;
        }
    }

    /**
     * What answers where a decision could not be had is for a wall
     * with a pattern: under a part it would say that the part is kept.
     */
    public static function checkUndecided(?callable $undecided, ?string $match): void
    {
        if ($undecided !== null && $match === null) {
            throw new InvalidArgumentException(
                'an answer for a decision that could not be had is for a wall with a pattern: under a part it would say that the part is kept'
            );
        }
    }

    /** Reports what went wrong in the owner's code, whatever goes wrong in reporting it. */
    public function failed(Throwable $failed): void
    {
        try {
            ($this->report)($failed);
        } catch (Throwable) {
        }
    }

    /**
     * The path of an address as it was sent, where it has one. A proxy
     * is asked with the whole address; what is no address, as the `*`
     * of OPTIONS, has no path to read.
     */
    public static function sent(string $target): ?string
    {
        $query = strpos($target, '?');
        $path = $query === false ? $target : substr($target, 0, $query);
        if (str_starts_with($path, '/')) {
            return $path;
        }
        if ($path === '') {
            return null;
        }
        $after = explode('://', $path, 2)[1] ?? null;
        if ($after === null) {
            return null;
        }

        return '/' . (explode('/', $after, 2)[1] ?? '');
    }

    /** What a pattern says between the marks it begins and ends with. */
    private static function body(string $pattern): string
    {
        $pattern = ltrim($pattern);
        $ends = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$pattern[0]] ?? $pattern[0];

        return trim(substr($pattern, 1, max((int) strrpos($pattern, $ends) - 1, 0)));
    }

    private function holds(string $place): bool
    {
        if ($this->tried !== null) {
            // Where the engine gives up on the pattern it says neither
            // that the place fits nor that it does not, and the place
            // is kept: only a place that does not fit is outside.
            return preg_match($this->tried, $place) !== 0;
        }

        return $place === $this->base || str_starts_with($place, $this->below);
    }
}
