<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Middleware;

use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Middleware\Internal\StoredCookie;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;

/**
 * Keeps a cookie session in memory. Install inside FollowRedirects to process every hop.
 *
 * @api
 */
final class CookieJar implements Middleware
{
    /**
     * @var array<string, StoredCookie>
     */
    private array $cookies = [];

    /**
     * @param positive-int $capacity maximum cookies retained, oldest first when full
     */
    public function __construct(
        private readonly int $capacity = 3000,
    ) {}

    public function handle(Request $request, Pipeline $pipeline): Response
    {
        $now = time();
        $host = $request->uri->getHost() ?? '';
        $path = $request->uri->getRawPath();
        $https = $request->uri->getScheme() === 'https';
        $matches = [];

        foreach ($this->cookies as $key => $cookie) {
            if ($cookie->expires !== null && $cookie->expires <= $now) {
                unset($this->cookies[$key]);

                continue;
            }

            if (!$request->headers->has('cookie') && (!$cookie->secure || $https)
                && ($cookie->hostOnly ? $host === $cookie->domain : StoredCookie::domainMatches($host, $cookie->domain))
                && $cookie->matchesPath($path === '' ? '/' : $path)
            ) {
                $matches[] = $cookie;
            }
        }

        if ($matches !== []) {
            usort($matches, static fn($a, $b) => \strlen($b->path) <=> \strlen($a->path));
            $pairs = array_map(static fn($cookie) => $cookie->name . '=' . $cookie->value, $matches);
            $request = $request->withHeader('Cookie', implode('; ', $pairs));
        }

        $response = $pipeline->proceed($request);
        $lines = $response->headers->all('set-cookie');

        if ($lines !== []) {
            $this->store($request, $lines, $now, $https);
        }

        return $response;
    }

    /**
     * @param non-empty-list<string> $lines
     */
    private function store(Request $request, array $lines, int $now, bool $https): void
    {
        $received = time();

        if ($received !== $now) {
            foreach ($this->cookies as $key => $cookie) {
                if ($cookie->expires !== null && $cookie->expires <= $received) {
                    unset($this->cookies[$key]);
                }
            }
        }

        foreach ($lines as $line) {
            $cookie = StoredCookie::parse($line, $request->uri, $received);

            if ($cookie === null || (!$https && $this->overlaysSecureCookie($cookie))) {
                continue;
            }

            $key = implode("\0", [$cookie->domain, $cookie->path, $cookie->name]);

            if ($cookie->expires !== null && $cookie->expires <= $received) {
                unset($this->cookies[$key]);
            } else {
                $this->cookies[$key] = $cookie;

                if (\count($this->cookies) > $this->capacity) {
                    unset($this->cookies[array_key_first($this->cookies)]);
                }
            }
        }
    }

    private function overlaysSecureCookie(StoredCookie $cookie): bool
    {
        return array_any($this->cookies, static fn($stored) => $stored->secure
            && $stored->name === $cookie->name
            && (StoredCookie::domainMatches($cookie->domain, $stored->domain)
                || StoredCookie::domainMatches($stored->domain, $cookie->domain))
            && $stored->matchesPath($cookie->path));
    }
}
