<?php

declare(strict_types=1);

namespace Example;

/** @api */
const LIMIT = 16;

function exceedsLimit(int $value): bool
{
    /** @var positive-int $limit */
    $limit = LIMIT;

    return $value > $limit;
}
-----
<?php

declare(strict_types=1);

namespace Example;

/**
 * @api
 */
const LIMIT = 16;

function exceedsLimit(int $value): bool
{
    /** @var positive-int */
    $limit = LIMIT;

    return $value > $limit;
}
