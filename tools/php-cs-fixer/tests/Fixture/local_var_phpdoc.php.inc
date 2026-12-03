<?php

declare(strict_types=1);

function example(): void
{
    /** @var ScopedValue<?Deferred<null>> $transaction used by $transaction */
    $transaction = new ScopedValue(null);

    /** @var callable(int $value): int $value */
    $value = callback();

    /** @var string $other */
    $value = text();

    /** @var int $value */
    $value[0] = 1;

    /** @var int $value */
    $value += 2;
}
-----
<?php

declare(strict_types=1);

function example(): void
{
    /** @var ScopedValue<?Deferred<null>> used by $transaction */
    $transaction = new ScopedValue(null);

    /** @var callable(int $value): int */
    $value = callback();

    /** @var string $other */
    $value = text();

    /** @var int $value */
    $value[0] = 1;

    /** @var int $value */
    $value += 2;
}
