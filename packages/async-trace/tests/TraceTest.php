<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use function Thesis\Async\async;
use function Thesis\Async\Trace\Tests\thrown;

#[Test]
final class TraceTest
{
    public function recordsToTheChosenFileAndReturnsTheCallbacksResult(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);

        try {
            $line = __LINE__ + 1;
            Assert::same(trace(static fn() => async(static fn() => 42), file: $file), 42);
            $contents = file_get_contents($file);
            \assert($contents !== false);
            Assert::true(str_contains($contents, '"format":"thesis/async-trace"'));
            Assert::true(str_contains($contents, '"outcome":"Returned"'));

            $html = (string) file_get_contents($file . '.html');
            Assert::same(preg_match('~<script type="application/json" id="trace-data">(.*?)</script>~s', $html, $data), 1);
            $snapshot = json_decode($data[1] ?? '', associative: true);
            \assert(\is_array($snapshot));
            $sources = $snapshot['sources'] ?? null;
            \assert(\is_array($sources));
            $snippet = $sources[__FILE__] ?? null;
            \assert(\is_array($snippet));
            $lines = file(__FILE__, FILE_IGNORE_NEW_LINES);
            \assert($lines !== false && isset($lines[$line - 1]));
            Assert::same($snapshot['name'] ?? null, basename($file));
            Assert::same($snapshot['contents'] ?? null, $contents);
            Assert::same($snippet[$line] ?? null, $lines[$line - 1]);
        } finally {
            unlink($file);
            unlink($file . '.html');
        }
    }

    public function createsSeparateRecordingsUnderTheWorkingDirectory(): void
    {
        $cwd = getcwd();
        \assert($cwd !== false);
        $configured = getenv('THESIS_TRACE_FILE');
        $directory = sys_get_temp_dir() . '/record-test-' . bin2hex(random_bytes(8));
        mkdir($directory);

        try {
            chdir($directory);
            putenv('THESIS_TRACE_FILE');
            trace(static fn() => async(static fn() => 42));
            Assert::same(file_get_contents('var/traces/.gitignore'), "*\n");
            file_put_contents('var/traces/.gitignore', "*.jsonl\n");

            putenv('THESIS_TRACE_FILE=');
            trace(static fn() => async(static fn() => 42));

            Assert::same(file_get_contents('var/traces/.gitignore'), "*.jsonl\n");
            $files = glob('var/traces/*.jsonl');
            \assert($files !== false);
            Assert::same(\count($files), 2);

            foreach ($files as $file) {
                Assert::same(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}(?:-\d+)?\.jsonl$/D', basename($file)), 1);
                $html = substr($file, 0, -\strlen('.jsonl')) . '.html';
                Assert::same(fileperms($html) & 0o077, 0);
                Assert::true(str_contains((string) file_get_contents($html), 'id="trace-data"'));
                Assert::same(fileperms($file) & 0o077, 0);
                Assert::true(str_contains((string) file_get_contents($file), '"outcome":"Returned"'));
            }
        } finally {
            chdir($cwd);
            putenv($configured === false ? 'THESIS_TRACE_FILE' : 'THESIS_TRACE_FILE=' . $configured);

            $files = glob($directory . '/var/traces/*');
            \assert($files !== false);

            foreach ($files as $file) {
                unlink($file);
            }

            if (is_file($directory . '/var/traces/.gitignore')) {
                unlink($directory . '/var/traces/.gitignore');
            }

            if (is_dir($directory . '/var/traces')) {
                rmdir($directory . '/var/traces');
            }

            if (is_dir($directory . '/var')) {
                rmdir($directory . '/var');
            }
            rmdir($directory);
        }
    }

    public function propagatesTheCallbacksError(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);
        $error = new \RuntimeException('Callback failed.');

        try {
            Assert::same(thrown(static fn() => trace(static fn() => throw $error, $file)), $error);
        } finally {
            unlink($file);
            unlink($file . '.html');
        }
    }
}
