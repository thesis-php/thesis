<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Http\Headers;
use Thesis\Http\Server\RequestIdGenerator;

final class TestRequestIdGenerator implements RequestIdGenerator
{
    private int $sequence = 0;

    public function next(Headers $headers): string
    {
        return 'test-' . ++$this->sequence;
    }
}
