<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Middleware\Internal;

use Uri\Rfc3986\Uri;
use function Thesis\Http\Internal\isToken;

/**
 * @internal
 */
final readonly class StoredCookie
{
    public static function parse(string $line, Uri $uri, int $now): ?self
    {
        if (\strlen($line) > 4096) {
            return null;
        }

        $parts = explode(';', $line);
        $pair = explode('=', array_shift($parts), 2);
        $name = trim($pair[0]);
        $value = trim($pair[1] ?? '');
        $octets = $value;

        if (\strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            $octets = substr($value, 1, -1);
        }

        if (!isset($pair[1]) || !isToken($name)
            || preg_match('/[^\x21\x23-\x2b\x2d-\x3a\x3c-\x5b\x5d-\x7e]/', $octets) === 1
        ) {
            return null;
        }

        $host = $uri->getHost() ?? '';

        if ($host === '' || !\in_array($uri->getScheme(), ['http', 'https'], true)) {
            return null;
        }

        $domain = $host;
        $hostOnly = true;
        $path = '';
        $secure = false;
        $maxAge = null;
        $expires = null;

        foreach ($parts as $part) {
            $attribute = explode('=', $part, 2);
            $argument = trim($attribute[1] ?? '');
            switch (strtolower(trim($attribute[0]))) {
                case 'secure':
                    $secure = true;
                    break;
                case 'domain':
                    if ($argument !== '') {
                        $domain = strtolower(str_starts_with($argument, '.') ? substr($argument, 1) : $argument);
                        $hostOnly = false;
                    }
                    break;
                case 'path':
                    $path = $argument;
                    break;
                case 'max-age':
                    if (preg_match('/^-?[0-9]+\z/', $argument) === 1) {
                        $maxAge = max(0, min((int) $argument, PHP_INT_MAX - $now));
                    }
                    break;
                case 'expires':
                    $expires = self::expiryDate($argument) ?? $expires;
                    break;
            }
        }

        if (($secure && $uri->getScheme() !== 'https')
            || (str_starts_with(strtolower($name), '__secure-') && !$secure)
            || (str_starts_with(strtolower($name), '__host-') && (!$secure || !$hostOnly || $path !== '/'))
        ) {
            return null;
        }

        if (!$hostOnly) {
            if (str_ends_with($domain, '.')
                || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || !self::domainMatches($host, $domain)
            ) {
                return null;
            }

            if (self::registrableDomain($domain) === null
                || filter_var($domain, FILTER_VALIDATE_IP) !== false
            ) {
                if ($domain !== $host) {
                    return null;
                }
                $hostOnly = true;
            }
        }

        if (!str_starts_with($path, '/')) {
            $raw = $uri->getRawPath();
            $slash = strrpos($raw, '/');
            $path = $slash === false || $slash === 0 ? '/' : substr($raw, 0, $slash);
        }

        $expires = $maxAge === null ? $expires : $now + $maxAge;

        return new self($name, $value, $domain, $hostOnly, $path, $secure, $expires);
    }

    private function __construct(
        public string $name,
        public string $value,
        public string $domain,
        public bool $hostOnly,
        public string $path,
        public bool $secure,
        public ?int $expires,
    ) {}

    public static function domainMatches(string $host, string $domain): bool
    {
        if ($host === $domain) {
            return true;
        }

        if ($domain === '' || !str_ends_with($host, '.' . $domain) || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        $site = self::registrableDomain($host);

        // Both names are suffixes of the same host at label boundaries.
        return $site !== null && \strlen($domain) >= \strlen($site);
    }

    public function matchesPath(string $path): bool
    {
        return $path === $this->path || (str_starts_with($path, $this->path)
            && (str_ends_with($this->path, '/') || $path[\strlen($this->path)] === '/'));
    }

    private static function registrableDomain(string $host): ?string
    {
        /** @var array<string, true> $rules */
        static $rules = self::loadSuffixes();

        $previous = null;

        while (true) {
            if (isset($rules['!' . $host])) {
                return $host;
            }

            $dot = strpos($host, '.');

            if ($dot === false || isset($rules[$host])) {
                return $previous;
            }

            $parent = substr($host, $dot + 1);

            if (isset($rules['*.' . $parent])) {
                return $previous;
            }

            $previous = $host;
            $host = $parent;
        }
    }

    /**
     * @return array<string, true>
     */
    private static function loadSuffixes(): array
    {
        $file = new \SplFileObject(\dirname(__DIR__, 4) . '/resources/public_suffix_list.dat');
        $rules = [];

        while (!$file->eof()) {
            // Only key presence is used by the lookup.
            // @infection-ignore TrueValue
            $rules[rtrim($file->fgets())] = true;
        }

        return $rules;
    }

    private static function expiryDate(string $value): ?int
    {
        // RFC 6265 dates have unordered tokens and always use UTC.
        $tokens = preg_split('/[\x09\x20-\x2f\x3b-\x40\x5b-\x60\x7b-\x7e]+/', strtolower($value));
        $months = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
        $day = $month = $year = $hour = $minute = $second = null;

        foreach ($tokens === false ? [] : $tokens as $token) {
            if ($hour === null && preg_match('/^(\d{1,2}):(\d{1,2}):(\d{1,2})(?:\D|$)/', $token, $time) === 1) {
                [, $hour, $minute, $second] = array_map(intval(...), $time);
            } elseif ($day === null && preg_match('/^\d{1,2}(?!\d)/', $token, $match) === 1) {
                $day = (int) $match[0];
            } elseif ($month === null && ($index = array_search(substr($token, 0, 3), $months, true)) !== false) {
                $month = $index + 1;
            } elseif ($year === null && preg_match('/^\d{2,4}(?!\d)/', $token, $match) === 1) {
                $year = (int) $match[0];

                if ($year < 100) {
                    $year += $year >= 70 ? 1900 : 2000;
                }
            }
        }

        if ($year === null || $year < 1601 || $month === null || $day === null || !checkdate($month, $day, $year)
            || $hour === null || $hour > 23 || $minute > 59 || $second > 59
        ) {
            return null;
        }

        $timestamp = gmmktime($hour, $minute, $second, $month, $day, $year);

        return $timestamp === false ? null : $timestamp;
    }
}
