<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Thesis\Http\BodyReader\Internal\IncomingBody;
use Thesis\Http\Client\ResponseBody as ResponseBodyInterface;

/**
 * @internal
 */
final class ResponseBody extends IncomingBody implements ResponseBodyInterface {}
