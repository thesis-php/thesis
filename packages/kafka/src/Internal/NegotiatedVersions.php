<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Protocol\VersionRange;

/**
 * @internal
 */
final class NegotiatedVersions implements \Countable
{
    /**
     * @param \SplObjectStorage<Generated\ApiKey, non-negative-int> $versions
     */
    public function __construct(
        // @phpstan-ignore parameter.defaultValue (Empty storage has no keys or values to infer from.)
        private \SplObjectStorage $versions = new \SplObjectStorage(),
    ) {}

    /**
     * @no-named-arguments
     */
    public function seed(Generated\ApiVersionsResponse\ApiVersion ...$versions): void
    {
        foreach ($versions as $entry) {
            $apiKey = Generated\ApiKey::tryFrom($entry->apiKey);

            if ($apiKey !== null) {
                $compatible = $apiKey
                    ->clientVersionRange()
                    ->negotiate(VersionRange::fromApiVersion($entry))
                ;

                if ($compatible !== null) {
                    $this->versions[$apiKey] = $compatible;
                }
            }
        }
    }

    /**
     * @return ?non-negative-int
     */
    public function versionOf(Generated\ApiKey $key): ?int
    {
        return $this->versions[$key] ?? null;
    }

    #[\Override]
    public function count(): int
    {
        return \count($this->versions);
    }
}
