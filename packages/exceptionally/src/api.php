<?php

declare(strict_types=1);

namespace Thesis;

use Thesis\Exceptionally\Internal\ErrorHandler;

/**
 * Calls the function and throws its errors at the levels as \ErrorException, and its false too.
 * Selected levels are thrown even under suppression. Errors at other levels go to the previous handler.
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
    return ErrorHandler::run($fn, $levels, reportedOnly: false);
}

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
function exceptionallyIfReported(callable $fn, int $levels = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED): mixed
{
    return ErrorHandler::run($fn, $levels, reportedOnly: true);
}
