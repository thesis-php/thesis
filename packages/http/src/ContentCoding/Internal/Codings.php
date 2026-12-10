<?php

declare(strict_types=1);

namespace Thesis\Http\ContentCoding\Internal;

use Thesis\Http\ContentDecoder;
use Thesis\Http\ContentEncoder;
use function Thesis\Http\Internal\isToken;

/**
 * @internal
 * @template-covariant T of ContentDecoder|ContentEncoder
 */
final readonly class Codings
{
    /**
     * @var array<non-empty-lowercase-string, T>
     */
    public array $byName;

    /**
     * @var array<array-key, non-empty-lowercase-string>
     */
    private array $canonical;

    /**
     * @param iterable<T> $codings
     */
    public function __construct(iterable $codings)
    {
        $byName = [];
        $canonical = [];

        foreach ($codings as $coding) {
            $names = $coding->names;
            $first = $names[0];

            foreach ($names as $name) {
                if (!isToken($name) || $name === '*' || $name === 'identity' || isset($canonical[$name])) {
                    throw new \InvalidArgumentException("Invalid or duplicate content coding '{$name}'.");
                }

                $canonical[$name] = $first;
            }

            $byName[$first] = $coding;
        }

        $this->canonical = $canonical;
        $this->byName = $byName;
    }

    /**
     * @return non-empty-lowercase-string|null
     */
    public function canonical(string $name): ?string
    {
        return $this->canonical[strtolower($name)] ?? null;
    }
}
