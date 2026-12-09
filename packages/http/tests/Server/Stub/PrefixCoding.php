<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\Body;
use Thesis\Http\ContentEncoder;

final class PrefixCoding implements ContentEncoder
{
    public array $names {
        get => ['prefix', 'x-prefix'];
    }

    public function encode(Body $body): Body
    {
        return new PrefixedBody($body);
    }
}
