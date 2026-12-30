<?php

declare(strict_types=1);

namespace Thesis\Kafka\Config;

use Testo\Assert;
use Testo\Test;
use Thesis\Kafka\Config;
use Thesis\Kafka\Exception\InvalidConfiguration;
use function Thesis\Kafka\thrown;

final readonly class EndpointTest
{
    #[Test]
    public function invalidSeedAddressesFailConfiguration(): void
    {
        foreach (['broker', ':9092', 'broker:', 'broker:tcp', 'broker:0', 'broker:65536'] as $address) {
            $failure = thrown(static fn() => new Config(seeds: [$address]));
            Assert::instanceOf($failure, InvalidConfiguration::class);
        }
    }

    #[Test]
    public function acceptsAnUnbracketedIpv6HostFromBrokerMetadata(): void
    {
        $endpoint = Endpoint::fromString('2001:db8::1:9092');
        Assert::same($endpoint->host, '2001:db8::1');
        Assert::same($endpoint->port, 9092);
    }

    #[Test]
    public function matchesBothHostAndPort(): void
    {
        $endpoint = new Endpoint('broker', 9092);

        Assert::true($endpoint->matches(new Endpoint('broker', 9092)));
        Assert::false($endpoint->matches(new Endpoint('broker', 9093)));
        Assert::false($endpoint->matches(new Endpoint('other', 9092)));
    }
}
