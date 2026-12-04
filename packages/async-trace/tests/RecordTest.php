<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\async;
use function Thesis\Async\Trace\Tests\thrown;

#[Test]
final class RecordTest
{
    public function recordsToTheChosenFileAndReturnsTheCallbacksResult(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);

        try {
            Assert::same(record(static fn() => async(static fn() => 42), file: $file), 42);
            $contents = file_get_contents($file);
            \assert($contents !== false);
            Assert::true(str_contains($contents, '"format":"thesis/async-trace"'));
            Assert::true(str_contains($contents, '"outcome":"Returned"'));
        } finally {
            unlink($file);
        }
    }

    public function propagatesTheCallbacksError(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);
        $error = new \RuntimeException('Callback failed.');

        try {
            Assert::same(thrown(static fn() => record(static fn() => throw $error, $file)), $error);
        } finally {
            unlink($file);
        }
    }
}
