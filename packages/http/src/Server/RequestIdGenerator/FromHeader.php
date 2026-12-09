<?php

declare(strict_types=1);

namespace Thesis\Http\Server\RequestIdGenerator;

use Thesis\Http\Headers;
use Thesis\Http\Server\RequestIdGenerator;
use function Thesis\Http\Internal\isToken;
use function Thesis\Http\Internal\quote;

/**
 * Accepts one request ID from the configured header or delegates to the fallback.
 *
 * @api
 */
final readonly class FromHeader implements RequestIdGenerator
{
    private RequestIdGenerator $fallback;

    /**
     * @throws \ValueError if the header name is invalid
     */
    public function __construct(
        private string $name = 'X-Request-Id',
        ?RequestIdGenerator $fallback = null,
    ) {
        if (!isToken($name)) {
            throw new \ValueError(\sprintf('A header name must be a token, got %s.', quote($name)));
        }

        $this->fallback = $fallback ?? Sequential::withRandomPrefix();
    }

    public function next(Headers $headers): string
    {
        $lines = $headers->all($this->name);

        if (\count($lines) === 1 && preg_match('~\A[A-Za-z0-9._:/-]{1,128}\z~', $lines[0]) === 1) {
            return $lines[0];
        }

        return $this->fallback->next($headers);
    }
}
