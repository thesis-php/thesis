<?php

declare(strict_types=1);

namespace Thesis\Async\Trace\Studio;

use function Thesis\Async\delay;
use function Thesis\exceptionally;
use function Thesis\Time\ms;

/**
 * @implements \IteratorAggregate<int, string>
 */
final readonly class TraceStream implements \IteratorAggregate
{
    public function __construct(
        private string $path,
    ) {}

    public function getIterator(): \Generator
    {
        $identity = null;
        $offset = 0;
        $pending = '';

        while (true) {
            $stream = exceptionally(fn() => fopen($this->path, 'r'));

            try {
                $stat = exceptionally(static fn() => fstat($stream));
                $current = [$stat['dev'], $stat['ino']];

                if ($identity !== $current || $stat['size'] < $offset) {
                    $identity = $current;
                    $offset = 0;
                    $pending = '';
                    $name = json_encode(basename($this->path), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                    yield "event: recording\ndata: {$name}\n\n";
                }

                if (exceptionally(static fn() => fseek($stream, $offset)) !== 0) {
                    throw new \RuntimeException('Cannot seek in the recording.');
                }

                $bytes = exceptionally(static fn() => fread($stream, 65536));
                $offset += \strlen($bytes);
                $end = strrpos($bytes, "\n");

                if ($end !== false) {
                    $records = $pending . substr($bytes, 0, $end + 1);
                    $pending = substr($bytes, $end + 1);
                    yield 'data: ' . json_encode($records, JSON_THROW_ON_ERROR) . "\n\n";
                } else {
                    $pending .= $bytes;
                }
            } finally {
                @fclose($stream);
            }

            if ($offset >= $stat['size']) {
                // Keep an idle stream writable and detect clients that have gone away.
                yield ": watching\n\n";
                delay(ms(500));
            }
        }
    }
}
