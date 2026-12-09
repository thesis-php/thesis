<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

use Thesis\Http\Server\Request;
use Thesis\Http\Status;

/**
 * @internal
 */
final readonly class FilePreconditions
{
    public const string DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    /**
     * @return Status::NOT_MODIFIED|Status::PRECONDITION_FAILED|null
     */
    public static function evaluate(Request $request, string $etag, int $modified): ?int
    {
        $match = $request->headers->get('if-match');
        $until = self::date($request->headers->get('if-unmodified-since'));

        if ($match === null ? $until !== null && $modified > $until : !self::matches($match, $etag, weak: false)) {
            return Status::PRECONDITION_FAILED;
        }

        $tags = $request->headers->get('if-none-match');
        $since = self::date($request->headers->get('if-modified-since'));
        $unchanged = $tags === null
            ? $since !== null && $modified <= $since
            : self::matches($tags, $etag, weak: true);

        return $unchanged ? Status::NOT_MODIFIED : null;
    }

    private static function matches(string $field, string $etag, bool $weak): bool
    {
        if (trim($field) === '*') {
            return true;
        }

        $item = '/\G[ \t]*(?:(W\/)?("[!#-~\x80-\xff]*")[ \t]*)?(?:,|$)/D';
        $offset = 0;
        $matched = false;

        while ($offset < \strlen($field)) {
            if (preg_match($item, $field, $tag, 0, $offset) !== 1) {
                return false;
            }

            $matched = $matched || (($tag[2] ?? null) === $etag && ($weak || $tag[1] === ''));
            $offset += \strlen($tag[0]);
        }

        return $matched;
    }

    private static function date(?string $field): ?int
    {
        if ($field === null) {
            return null;
        }

        // File timestamps use whole Unix seconds. The leap second still precedes the next minute.
        if (preg_match('/:60(?= GMT$| [0-9]{4}$)/D', $field, $seconds, PREG_OFFSET_CAPTURE) === 1) {
            $field = substr_replace($field, ':59', $seconds[0][1], 3);
        }

        $format = self::DATE_FORMAT;

        if (preg_match('/^([A-Za-z]+, )([0-9]{2}-[A-Za-z]{3}-)([0-9]{2})( .+)$/D', $field, $parts) === 1) {
            // RFC 850 uses the most recent year with these digits at most 50 years in the future.
            $limit = new \DateTimeImmutable('now', new \DateTimeZone('GMT'))->modify('+50 years');
            $limitYear = (int) $limit->format('Y');
            $year = intdiv($limitYear, 100) * 100 + (int) $parts[3];
            $candidate = strtotime($parts[2] . $year . $parts[4]);

            if ($candidate !== false && $candidate > $limit->getTimestamp()) {
                $year -= 100;
            }

            $field = $parts[1] . $parts[2] . $year . $parts[4];
            $format = 'l, d-M-Y H:i:s \G\M\T';
        } elseif (!str_contains($field, ',')) {
            $format = 'D M d H:i:s Y';

            if (preg_match('/^[A-Za-z]{3} [A-Za-z]{3}  [1-9] /', $field) === 1) {
                $field = substr_replace($field, '0', 8, 1);
            }
        }

        $date = \DateTimeImmutable::createFromFormat('!' . $format, $field, new \DateTimeZone('GMT'));

        return $date !== false && $date->format($format) === $field ? $date->getTimestamp() : null;
    }
}
