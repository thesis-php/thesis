<?php

declare(strict_types=1);

namespace Thesis\Kafka\Producer;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Kafka\Exception\InvalidConfiguration;
use function Thesis\Time\ms;
use function Thesis\Time\sec;
use function Thesis\Time\toNs;

final readonly class ConfigTest
{
    #[Test]
    public function defaults(): void
    {
        $config = new Config();

        Assert::same($config->batchSize, Config::DEFAULT_BATCH_SIZE);
        Assert::same(toNs($config->linger), toNs(ms(Config::DEFAULT_LINGER_MS)));
        Assert::same(toNs($config->produceTimeout), toNs(sec(Config::DEFAULT_PRODUCE_TIMEOUT_SECS)));
    }

    #[Test]
    public function idempotentWithInvalidAcks(): void
    {
        Expect::exception(new InvalidConfiguration('Idempotent producer requires Acks::All'));

        new Config(
            acks: Acks::Leader,
            enableIdempotence: true,
        );
    }

    #[Test]
    public function idempotentWithInvalidMaxInflightProduceRequests(): void
    {
        Expect::exception(new InvalidConfiguration('Idempotent producer requires $maxInflightProduceRequest=1'));

        new Config(
            maxInflightProduceRequest: 5,
            enableIdempotence: true,
        );
    }
}
