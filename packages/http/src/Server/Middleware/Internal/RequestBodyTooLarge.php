<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Middleware\Internal;

use Thesis\Io\IoException;

/**
 * @internal
 */
final class RequestBodyTooLarge extends IoException {}
