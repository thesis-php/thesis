<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Stub;

use Thesis\Io\WriteFailed;
use Thesis\Io\Writer;
use Time\Duration;
use function Thesis\Async\delay;

final class RecordingWriter implements Writer
{
    public string $bytes = '';

    public int $writes = 0;

    public function __construct(
        private readonly ?Duration $wait = null,
        private readonly ?WriteFailed $failure = null,
    ) {}

    public function write(string $bytes): void
    {
        if ($this->wait !== null) {
            delay($this->wait);
        }

        ++$this->writes;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->bytes .= $bytes;
    }
}
