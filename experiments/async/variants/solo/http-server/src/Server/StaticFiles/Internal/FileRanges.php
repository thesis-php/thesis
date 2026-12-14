<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

/**
 * @internal
 */
final readonly class FileRanges
{
    /**
     * @return list<array{int, int}>|null
     */
    public static function parse(string $field, int $size): ?array
    {
        if (strncasecmp($field, 'bytes=', 6) !== 0 || substr_count($field, ',') >= 16) {
            return null;
        }

        $parts = explode(',', substr($field, 6));
        $ranges = [];
        $hasMember = false;

        foreach ($parts as $position => $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            // A nonzero suffix is satisfiable even on an empty representation. Send the full empty body.
            if ($size === 0 && preg_match('/^-[0-9]*[1-9][0-9]*\z/', $part) === 1) {
                return null;
            }

            $hasMember = true;
            $bounds = self::range($part, $size);

            if ($bounds === null) {
                return null;
            }

            [$start, $end] = $bounds;

            if ($start > $end) {
                continue;
            }

            foreach ($ranges as $index => [$first, $last]) {
                if ($end + 1 < $first || $last + 1 < $start) {
                    continue;
                }

                $start = min($start, $first);
                $end = max($end, $last);
                $position = min($position, $index);
                unset($ranges[$index]);
            }

            $ranges[$position] = [$start, $end];
        }

        ksort($ranges);

        return $hasMember ? array_values($ranges) : null;
    }

    /**
     * @return array{int, int}|null inclusive bounds, or null to ignore an invalid or unsupported range
     */
    private static function range(string $field, int $size): ?array
    {
        if (preg_match('/^([0-9]*)-([0-9]*)\z/', $field, $parts) !== 1) {
            return null;
        }

        [, $start, $end] = $parts;

        if ($start === '') {
            // If the suffix exceeds PHP_INT_MAX, both forms clamp the negative offset to zero.
            // @infection-ignore CastInt
            return $end === '' ? null : [max(0, $size - (int) $end), $size - 1];
        }

        $first = ltrim($start, '0');
        $last = ltrim($end, '0');

        if ($end !== '' && (\strlen($first) > \strlen($last)
            || (\strlen($first) === \strlen($last) && strcmp($first, $last) > 0))) {
            return null;
        }

        return [(int) $start, $end === '' ? $size - 1 : min((int) $end, $size - 1)];
    }
}
