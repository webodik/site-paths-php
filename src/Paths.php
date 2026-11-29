<?php

declare(strict_types=1);

namespace SitePaths;

/**
 * How a path is read.
 *
 * A wall compares a request's path with the part it keeps. Servers read
 * a path in more than one way, so the path is read as the most forgiving
 * of them would: escapes decoded, a backslash or a doubled slash as one
 * slash, what follows a semicolon in a segment left out, dots resolved,
 * the letters A to Z made small. Some servers take what follows a
 * semicolon for parameters of the segment and find the route without
 * them.
 *
 * The reading is held to two lists that every implementation of it
 * shares, in tests/vectors.
 */
final class Paths
{
    /**
     * The most segments a path is read to. No site has a page deeper,
     * and reading on would cost time that whoever writes a long address
     * decides.
     */
    private const DEEPEST = 64;

    /** The mark for a letter, where bytes are none. */
    private const NO_LETTER = "\u{FFFD}";

    /** A path as the most forgiving server would read it. */
    public static function plain(string $path): string
    {
        return self::read($path)->plain;
    }

    /**
     * Reads a path as it was asked for, escapes and all. A wall asks
     * only where a path stands and whether it is deeper than paths are
     * read: with $whole false its segments are read no further than
     * says that.
     *
     * @internal
     */
    public static function read(string $path, bool $whole = true): Reading
    {
        // The path's bytes: an escape is the byte it names.
        $merged = strtr(self::lettered(rawurldecode($path)), '\\ABCDEFGHIJKLMNOPQRSTUVWXYZ', '/abcdefghijklmnopqrstuvwxyz');
        $endsInSlash = str_ends_with($merged, '/');
        $slash = $endsInSlash;
        // Where the path stands so far.
        $place = '';
        $stood = [];
        $segments = 0;
        foreach (explode('/', $merged) as $segment) {
            $parameters = strpos($segment, ';');
            $piece = $parameters === false ? $segment : substr($segment, 0, $parameters);
            if ($piece === '') {
                continue;
            }
            $segments++;
            if (! $whole && $segments > self::DEEPEST) {
                break;
            }
            if ($piece === '.' || $piece === '..') {
                if ($piece === '..') {
                    $place = substr($place, 0, (int) strrpos($place, '/'));
                }
                $slash = true;
                continue;
            }
            $place .= '/' . $piece;
            if ($segments <= self::DEEPEST) {
                $stood[] = $place;
            }
            $slash = $endsInSlash;
        }
        $plain = match (true) {
            $place === '' => '/',
            $slash => $place . '/',
            default => $place,
        };
        if ($stood === [] || $stood[count($stood) - 1] !== $plain) {
            $stood[] = $plain;
        }

        return new Reading($plain, $stood, $segments > self::DEEPEST);
    }

    /**
     * Reads bytes as letters. Bytes that are no letter read as the mark
     * for one: one mark for each run of bytes that begins a letter and
     * does not end it, and one for each byte that begins none, as every
     * other implementation of the reading takes them.
     */
    private static function lettered(string $bytes): string
    {
        if (preg_match('//u', $bytes) === 1) {
            return $bytes;
        }
        $letters = '';
        $length = strlen($bytes);
        for ($at = 0; $at < $length;) {
            $size = self::letter($bytes, $at, $length);
            if ($size > 0) {
                $letters .= substr($bytes, $at, $size);
                $at += $size;
                continue;
            }
            $letters .= self::NO_LETTER;
            $at -= $size;
        }

        return $letters;
    }

    /**
     * How many bytes the letter at a place takes. Where the bytes there
     * are no letter: how many of them still begin one, at least the
     * first, as a number below nought.
     */
    private static function letter(string $bytes, int $at, int $length): int
    {
        $first = ord($bytes[$at]);
        if ($first < 0x80) {
            return 1;
        }
        // How many bytes follow the first, and what the second may be.
        [$more, $low, $high] = match (true) {
            $first >= 0xC2 && $first <= 0xDF => [1, 0x80, 0xBF],
            $first === 0xE0 => [2, 0xA0, 0xBF],
            $first === 0xED => [2, 0x80, 0x9F],
            $first >= 0xE1 && $first <= 0xEF => [2, 0x80, 0xBF],
            $first === 0xF0 => [3, 0x90, 0xBF],
            $first === 0xF4 => [3, 0x80, 0x8F],
            $first >= 0xF1 && $first <= 0xF3 => [3, 0x80, 0xBF],
            default => [0, 0, 0],
        };
        if ($more === 0) {
            return -1;
        }
        $taken = 1;
        while ($taken <= $more && $at + $taken < $length) {
            $next = ord($bytes[$at + $taken]);
            if ($next < $low || $next > $high) {
                break;
            }
            $taken++;
            [$low, $high] = [0x80, 0xBF];
        }

        return $taken === $more + 1 ? $taken : -$taken;
    }
}
