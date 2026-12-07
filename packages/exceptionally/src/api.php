<?php

declare(strict_types=1);

namespace Thesis;

use Thesis\Exceptionally\Internal\ErrorHandler;

/**
 * Calls the function and throws its errors at the levels as \ErrorException, and its false too.
 * Suppressed errors and errors at other levels go to the previous handler.
 * The callable must stay in the current fiber and restore any error handlers it installs.
 *
 * @api
 * @template T
 * @param callable(): T $fn
 * @return (T is false ? never : T)
 * @throws \ErrorException
 */
function exceptionally(callable $fn, int $levels = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED): mixed
{
    new ErrorHandler($levels);

    try {
        $result = $fn();
    } finally {
        restore_error_handler();
    }

    if ($result === false) {
        // E_WARNING: it stands for the warning that a function of PHP fails with
        throw new \ErrorException('The function returned false and no error was thrown', severity: E_WARNING);
    }

    return $result;
}
