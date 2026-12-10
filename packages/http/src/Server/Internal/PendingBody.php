<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use const Thesis\Http\EMPTY_BODY;

/**
 * @internal
 */
final class PendingBody
{
    public function __construct(
        private null|string|BodyReader $body,
    ) {}

    public function take(): BodyReader
    {
        $body = $this->body ?? throw new \LogicException('The message body has already been taken.');
        $this->body = null;

        if ($body === '') {
            return EMPTY_BODY;
        }

        return \is_string($body) ? new InMemory($body) : $body;
    }

    public function __destruct()
    {
        if ($this->body instanceof BodyReader) {
            $this->body->close();
        }
    }
}
