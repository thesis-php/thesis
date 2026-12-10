<?php

declare(strict_types=1);

namespace Thesis\Http\Body\Internal;

use Thesis\Http\Body\InMemory;
use Thesis\Http\BodyReader;
use const Thesis\Http\EMPTY_BODY;

/**
 * @internal
 */
final class PendingBody
{
    /**
     * @var null|string|BodyReader|(\Closure(): BodyReader)
     */
    private null|string|BodyReader|\Closure $body;

    /**
     * @param string|BodyReader|(\Closure(): BodyReader) $body
     */
    public function __construct(string|BodyReader|\Closure $body)
    {
        $this->body = $body;
    }

    public function take(): BodyReader
    {
        $body = $this->body ?? throw new \LogicException('The message body has already been taken.');
        $this->body = null;

        if ($body instanceof \Closure) {
            return $body();
        }

        if ($body === '') {
            return EMPTY_BODY;
        }

        return \is_string($body) ? new InMemory($body) : $body;
    }

    public function close(): void
    {
        $body = $this->body;
        $this->body = null;

        if ($body instanceof BodyReader) {
            $body->close();
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
