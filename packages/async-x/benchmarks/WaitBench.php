<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Benchmarks;

use Tally\Attribute\DataProvider;
use Tally\Attribute\Linear;
use Tally\Attribute\Linearithmic;
use Tally\Attribute\Warmup;
use Thesis\AsyncX\Channel;
use Thesis\AsyncX\Group;
use Thesis\AsyncX\LocalSemaphore;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\checkpoint;
use function Thesis\AsyncX\delay;
use const Thesis\Time\ZERO_DURATION;

#[Warmup(1)]
final class WaitBench
{
    /**
     * @return array<string, array{positive-int}>
     */
    public static function counts(): array
    {
        return ['256 waits' => [256], '1024 waits' => [1024]];
    }

    #[DataProvider('counts')]
    #[Linear('count')]
    public function benchDrainWaitingSenders(int $count): void
    {
        async(static function (Group $group) use ($count) {
            /** @var Channel<int> */
            $channel = new Channel(0);
            for ($i = 0; $i < $count; ++$i) {
                $group->task(static fn() => $channel->send($i));
            }
            checkpoint();

            for ($i = 0; $i < $count; ++$i) {
                $channel->receive();
            }
        });
    }

    #[DataProvider('counts')]
    #[Linear('count')]
    public function benchSemaphoreHandover(int $count): void
    {
        async(static function (Group $group) use ($count) {
            $semaphore = new LocalSemaphore(1);
            $lock = $semaphore->acquire();
            for ($i = 0; $i < $count; ++$i) {
                $group->task(static fn() => $semaphore->acquire()->release());
            }
            checkpoint();
            $lock->release();
        });
    }

    #[DataProvider('counts')]
    #[Linear('count')]
    public function benchCheckpoints(int $count): void
    {
        async(static function () use ($count) {
            for ($i = 0; $i < $count; ++$i) {
                checkpoint();
            }
        });
    }

    #[DataProvider('counts')]
    #[Linear('count')]
    public function benchAwaitChild(int $count): void
    {
        async(static function (Group $group) use ($count) {
            for ($i = 0; $i < $count; ++$i) {
                $group->task(static fn() => null)->await();
            }
        });
    }

    #[DataProvider('counts')]
    #[Linearithmic('count')]
    public function benchSleepingTasks(int $count): void
    {
        async(static function (Group $group) use ($count) {
            for ($i = 0; $i < $count; ++$i) {
                $group->task(static fn() => delay(ZERO_DURATION));
            }
        });
    }
}
