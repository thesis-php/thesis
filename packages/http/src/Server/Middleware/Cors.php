<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware;

use Thesis\Http\Method;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Middleware;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;
use Time\Duration;
use function Thesis\Http\Internal\isToken;
use function Thesis\Time\toSec;
use const Thesis\Time\ZERO_DURATION;

/**
 * Shares responses with the configured browser origins and answers their preflights.
 *
 * @api
 */
final readonly class Cors implements Middleware
{
    /**
     * @var list<string>
     */
    private array $headers;

    private string $exposedNames;

    private ?int $maxAgeSeconds;

    /**
     * @param non-empty-list<non-empty-string> $origins exact serialized origins, or ['*'] for public access
     * @param non-empty-list<non-empty-string> $methods methods to share with these origins
     * @param list<non-empty-string> $headers request headers to allow in preflights
     * @param list<non-empty-string> $exposeHeaders response header names browser code may read
     * @param ?Duration $maxAge preflight cache lifetime in whole seconds (rounded down), or null to omit the header
     * @throws \InvalidArgumentException for invalid tokens, an invalid wildcard policy or a negative cache lifetime
     */
    public function __construct(
        private array $origins,
        private array $methods = [Method::GET, Method::HEAD],
        array $headers = [],
        private bool $credentials = false,
        array $exposeHeaders = [],
        ?Duration $maxAge = null,
    ) {
        if (\in_array('*', $origins, strict: true) && ($origins !== ['*'] || $credentials)) {
            throw new \InvalidArgumentException('A wildcard origin must stand alone and cannot allow credentials.');
        }

        foreach ([...$methods, ...$headers, ...$exposeHeaders] as $token) {
            if (!isToken($token) || $token === '*') {
                throw new \InvalidArgumentException('CORS methods and header names must be explicit tokens.');
            }
        }

        if ($maxAge !== null && $maxAge < ZERO_DURATION) {
            throw new \InvalidArgumentException('CORS max age must be non-negative.');
        }

        $this->maxAgeSeconds = $maxAge === null ? null : toSec($maxAge, \RoundingMode::NegativeInfinity);
        $this->exposedNames = implode(', ', $exposeHeaders);
        $this->headers = array_map(strtolower(...), $headers);
    }

    public function handle(Request $request, Context $context, callable $next): Response
    {
        $origin = $request->headers->get('origin');
        $method = $request->headers->get('access-control-request-method');
        $preflight = $request->method === Method::OPTIONS && $origin !== null && $method !== null;
        $allowed = $origin !== null && $origin !== '' && \count($request->headers->all('origin')) === 1
            && ($this->origins === ['*'] || \in_array($origin, $this->origins, strict: true))
            && \in_array($preflight ? $method : $request->method, $this->methods, strict: true);

        if ($preflight) {
            $requested = $request->headers->get('access-control-request-headers');

            if (!$allowed || !$this->allowsHeaders($requested)) {
                return $context->errorHandler->handleError(Status::FORBIDDEN, $request);
            }

            $response = new Response(Status::NO_CONTENT, ['access-control-allow-methods' => $method]);

            if ($this->maxAgeSeconds !== null) {
                $response = $response->withHeader('access-control-max-age', (string) $this->maxAgeSeconds);
            }

            if ($requested !== null) {
                $response = $response->withHeader('access-control-allow-headers', $requested);
            }
        } else {
            $response = $next();
        }

        $vary = array_map(trim(...), explode(',', strtolower($response->headers->get('vary') ?? '')));

        if (!\in_array('*', $vary, strict: true) && !\in_array('origin', $vary, strict: true)) {
            $response = $response->withAddedHeader('vary', 'Origin');
        }

        if (!$allowed) {
            return $response->withoutHeader('access-control-allow-origin');
        }

        $response = $response->withHeader('access-control-allow-origin', $this->origins === ['*'] ? '*' : $origin);

        if (!$preflight) {
            $response = $this->exposedNames === ''
                ? $response->withoutHeader('access-control-expose-headers')
                : $response->withHeader('access-control-expose-headers', $this->exposedNames);
        }

        return $this->credentials
            ? $response->withHeader('access-control-allow-credentials', 'true')
            : $response->withoutHeader('access-control-allow-credentials');
    }

    private function allowsHeaders(?string $requested): bool
    {
        if ($requested === null) {
            return true;
        }

        $names = explode(',', strtolower($requested));

        return array_all($names, fn($name) => \in_array(trim($name), $this->headers, strict: true));
    }
}
