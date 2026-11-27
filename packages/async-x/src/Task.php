<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

use Thesis\AsyncX\Internal\State;
use function Thesis\AsyncX\Internal\loop;

/**
 * @api
 *
 * @template-covariant T = mixed
 */
final class Task
{
    /**
     * @template R
     * @param callable(): R $body
     * @return self<R>
     */
    public static function root(callable $body): self
    {
        return new self($body);
    }

    private State $state = State::Pending;

    /**
     * @var T
     */
    private mixed $value;

    private \Throwable $error;

    /**
     * @var list<\Fiber<mixed, T, mixed, void>>
     */
    private array $fibers = [];

    /**
     * @var array<int, self>
     */
    private array $children = [];

    /**
     * @param callable(): T $body
     */
    private function __construct(
        callable $body,
        public readonly ?self $parent = null,
    ) {
        loop()->queueTask(function () use ($body): void {
            try {
                $value = $body();
            } catch (\Throwable $error) {
                $this->fail($error);

                return;
            } finally {
                if ($this->parent !== null) {
                    unset($this->parent->children[spl_object_id($this)]);
                }
            }

            $this->succeed($value);
        });
    }

    public function await(): mixed
    {
        if ($this->state === State::Pending) {
            /** @var ?\Fiber<mixed, T, mixed, void> */
            $fiber = \Fiber::getCurrent();

            if ($fiber !== null) {
                $this->fibers[] = $fiber;

                return \Fiber::suspend();
            }

            loop()->run($this->isComplete(...));
        }

        return match ($this->state) {
            State::Pending => throw new \LogicException('The task is still pending.'),
            State::Succeeded => $this->value,
            State::Failed => throw $this->error,
        };
    }

    private function isComplete(): bool
    {
        return $this->state !== State::Pending;
    }

    private function succeed(mixed $value): void
    {
        $this->state = State::Succeeded;
        $this->value = $value;

        foreach ($this->fibers as $fiber) {
            loop()->queue(static fn() => $fiber->resume($value));
        }
    }

    private function fail(\Throwable $error): void
    {
        $this->state = State::Failed;
        $this->error = $error;

        foreach ($this->fibers as $fiber) {
            loop()->queue(static fn() => $fiber->throw($error));
        }
    }

    /**
     * @template S
     * @param callable(): S $body
     * @return self<S>
     */
    public function spawn(callable $body): self
    {
        $child = new self($body, $this);
        $this->children[spl_object_id($child)] = $child;

        return $child;
    }
}
