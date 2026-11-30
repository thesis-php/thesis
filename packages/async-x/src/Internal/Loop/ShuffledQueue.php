<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Thesis\AsyncX\Internal\Suspension;
use Thesis\AsyncX\Internal\Task;

/**
 * @internal
 */
final class ShuffledQueue
{
    private readonly Randomizer $randomizer;

    /**
     * @var array<int, Task|Suspension|(\Closure(): void)>
     */
    private array $items = [];

    private int $head = 0;

    public function __construct(int $seed)
    {
        $this->randomizer = new Randomizer(new Xoshiro256StarStar($seed));
    }

    /**
     * @param Task|Suspension|(\Closure(): void) $work
     */
    public function enqueue(Task|Suspension|\Closure $work): void
    {
        $this->items[] = $work;
    }

    public function shuffle(): void
    {
        $this->items = $this->randomizer->shuffleArray($this->items);
        $this->head = 0;
    }

    /**
     * @return Task|Suspension|(\Closure(): void)
     */
    public function dequeue(): Task|Suspension|\Closure
    {
        $work = $this->items[$this->head] ?? throw new \UnderflowException();
        unset($this->items[$this->head]);
        ++$this->head;

        return $work;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * @return non-negative-int
     */
    public function count(): int
    {
        return \count($this->items);
    }
}
