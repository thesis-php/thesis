<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\BodyReader;
use Thesis\Http\ContentEncoder;

final class PrefixCoding implements ContentEncoder
{
    public array $names {
        get => ['prefix', 'x-prefix'];
    }

    public function encode(BodyReader $body): BodyReader
    {
        return new PrefixedBodyReader($body);
    }
}
