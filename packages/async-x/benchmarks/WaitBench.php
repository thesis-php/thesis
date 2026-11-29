<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Benchmarks;

use Tally\Attribute\DataProvider;
use Tally\Attribute\Linear;
use Tally\Attribute\Linearithmic;
use Tally\Attribute\Warmup;
use function Thesis\AsyncX\checkpoint;
use function Thesis\AsyncX\delay;
use function Thesis\AsyncX\task;
use const Thesis\Time\ZERO;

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
    public function benchCheckpoints(int $count): void
    {
        task(static function () use ($count) {
            for ($i = 0; $i < $count; ++$i) {
                checkpoint();
            }
        })->await();
    }

    #[DataProvider('counts')]
    #[Linear('count')]
    public function benchAwaitChild(int $count): void
    {
        task(static function () use ($count) {
            for ($i = 0; $i < $count; ++$i) {
                task(static fn() => null)->await();
            }
        })->await();
    }

    #[DataProvider('counts')]
    #[Linearithmic('count')]
    public function benchSleepingTasks(int $count): void
    {
        task(static function () use ($count) {
            for ($i = 0; $i < $count; ++$i) {
                task(static fn() => delay(ZERO));
            }
        })->await();
    }
}
