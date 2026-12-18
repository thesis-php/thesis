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
    private const string CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-';

    /**
     * @param non-empty-string $name
     * @throws \ValueError if the header name is invalid
     */
    public function __construct(
        private string $name = 'X-Request-Id',
        private RequestIdGenerator $fallback = new WithRandomPrefix(new Sequential()),
    ) {
        if (!isToken($name)) {
            throw new \ValueError(\sprintf('A header name must be a token, got %s.', quote($name)));
        }
    }

    public function next(Headers $headers): string
    {
        $lines = $headers->all($this->name);

        if (\count($lines) === 1) {
            $id = $lines[0];
            $length = \strlen($id);

            if ($id !== '' && $length <= 128 && strspn($id, self::CHARACTERS) === $length) {
                return $id;
            }
        }

        return $this->fallback->next($headers);
    }
}
