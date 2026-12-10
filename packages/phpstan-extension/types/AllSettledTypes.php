<?php

declare(strict_types=1);

namespace Thesis\PhpstanExtension;

use function PHPStan\Testing\assertType;
use function Thesis\Async\allSettled;

/**
 * Not called: `make phpstan` checks the assertions when it analyses the file.
 *
 * @param array<string, callable(): int> $tasks
 * @param list<callable(): int> $list
 * @param non-empty-array<string, callable(): int> $nonEmpty
 * @param callable(): \DateTimeImmutable $date
 */
function allSettledReturnsShapeOfOutcomes(array $tasks, array $list, array $nonEmpty, callable $date): void
{
    $outcomes = allSettled(['user' => static fn() => 'alice', 'date' => $date]);
    assertType("'alice'", $outcomes['user']->get());
    assertType('DateTimeImmutable', $outcomes['date']->get());

    assertType('array<string, Thesis\Async\Settled<int>>', allSettled($tasks));
    assertType('list<Thesis\Async\Settled<int>>', allSettled($list));
    assertType('non-empty-array<string, Thesis\Async\Settled<int>>', allSettled($nonEmpty));
}
