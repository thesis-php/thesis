<?php

declare(strict_types=1);

namespace Thesis\Http;

use function Thesis\Http\Server\Internal\isToken;

/**
 * @api
 */
final readonly class Cookies
{
    /**
     * @var array<int|string, non-empty-list<string>>
     */
    private array $values;

    public function __construct(Headers $headers)
    {
        $values = [];

        foreach ($headers->all('cookie') as $line) {
            foreach (explode(';', $line) as $pair) {
                $parts = explode('=', trim($pair, " \t"), 2);

                if (isset($parts[1]) && isToken($parts[0])) {
                    $values[$parts[0]][] = $parts[1];
                }
            }
        }

        $this->values = $values;
    }

    public function get(string $name): ?string
    {
        return $this->values[$name][0] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]);
    }

    /**
     * @return list<string>
     */
    public function all(string $name): array
    {
        return $this->values[$name] ?? [];
    }
}
