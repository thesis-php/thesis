<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Data\DataSet;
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
            $header = TaskEventCodec::decode(explode("\n", $contents, 2)[0]);
            \assert($header instanceof Header);
            Assert::same($header->location?->file, __FILE__);
            Assert::same($header->location->line, $line);
            Assert::true(str_contains($contents, '"outcome":"Returned"'));

            $snapshot = self::snapshot($file);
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

    public function stopsRecordingBeforeTheNextTask(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);

        try {
            $line = __LINE__ + 1;
            $recording = startTracing($file);
            async(static fn() => 1);
            $recording->stop();
            $contents = file_get_contents($file);
            \assert($contents !== false);
            $header = TaskEventCodec::decode(explode("\n", $contents, 2)[0]);
            \assert($header instanceof Header);
            Assert::same($header->location?->file, __FILE__);
            Assert::same($header->location->line, $line);
            Assert::true(str_contains($contents, '"outcome":"Returned"'));
            Assert::same(self::snapshot($file)['contents'] ?? null, $contents);
            async(static fn() => 2);
            $recording->stop();
            Assert::same(file_get_contents($file), $contents);
        } finally {
            @unlink($file);
            @unlink($file . '.html');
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
            $run = static fn() => async(static fn() => throw $error);
            Assert::same(thrown(static fn() => trace($run, $file)), $error);
            Assert::true(str_contains((string) file_get_contents($file), '"outcome":"Failed"'));
        } finally {
            unlink($file);
            unlink($file . '.html');
        }
    }

    #[DataSet(['return;', 0, '', '', true])]
    #[DataSet(['exit(23);', 23])]
    #[DataSet(['pcntl_signal(SIGCHLD, SIG_IGN); exit(23);', 23])]
    #[DataSet([
        'fclose(STDERR); set_error_handler(static fn() => throw new ErrorException()); exit(23);',
        23,
        '',
        'closed stderr',
    ])]
    #[DataSet(['exit(23);', 23, '', 'blocked destination'])]
    #[DataSet(['exit(23);', 23, '', 'disabled proc_open'])]
    #[DataSet(['putenv("PHPRC=" . $GLOBALS["argv"][2] . ".config"); exit(23);', 23, 'timed out', 'timeout'])]
    #[DataSet([
        <<<'PHP'
            register_shutdown_function(static function () {
                if (!str_contains(error_get_last()['message'] ?? '', 'Cannot redeclare')) {
                    fwrite(STDERR, "The application shutdown handler lost the fatal error.\n");
                }
            });
            function duplicate() {}
            eval('function duplicate() {}');
            PHP,
        255,
        'Cannot redeclare',
    ])]
    #[DataSet(['function duplicate() {} eval("function duplicate() {}");', 255, 'Cannot redeclare', 'blocked destination'])]
    #[DataSet(['while (true) { $GLOBALS["blocks"][] = str_repeat("x", 8192); }', 255, 'Allowed memory size'])]
    #[DataSet([
        'while (memory_get_usage() < 31.3 * 1024 * 1024) { $GLOBALS["b"][] = str_repeat("x", 8192); } exit(23);',
        23,
    ])]
    public function savesTheActiveTaskAndPrintsTheLinkOnShutdown(
        string $body,
        int $status,
        string $error = '',
        string $failure = '',
        bool $standalone = false,
    ): void {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);
        $code = <<<'PHP'
            require $argv[1];
            $run = static fn() => Thesis\Async\async(static fn() => eval($argv[3]));
            if ($argv[4] === 'standalone') {
                Thesis\Async\Trace\startTracing($argv[2]);
                $run();
            } else {
                Thesis\Async\Trace\trace($run, $argv[2]);
            }
            PHP;

        try {
            if ($failure === 'blocked destination') {
                mkdir($file . '.html');
            }

            if ($failure === 'timeout') {
                // PHP waits for a writer before it can read the exporter's configuration.
                mkdir($file . '.config');
                posix_mkfifo($file . '.config/php.ini', 0o600);
            }
            $disabled = $failure === 'disabled proc_open' ? 'proc_open' : '';
            $process = proc_open(
                command: [
                    PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr',
                    '-d', 'disable_functions=' . $disabled, '-r', $code, \dirname(__DIR__, 3) . '/vendor/autoload.php',
                    $file, $body, $standalone ? 'standalone' : 'callback',
                ],
                descriptor_spec: [2 => ['pipe', 'w']],
                pipes: $pipes,
            );
            \assert(\is_resource($process) && isset($pipes[2]));
            stream_set_timeout($pipes[2], 15);
            $output = stream_get_contents($pipes[2]);

            if ($failure === 'timeout' && stream_get_meta_data($pipes[2])['timed_out']) {
                // Release the exporter so a regression fails the test and the runner can continue.
                $config = fopen($file . '.config/php.ini', 'r+');
                \assert($config !== false);
                fclose($config);
            }

            fclose($pipes[2]);
            Assert::same(proc_close($process), $status);
            \assert($output !== false);

            if ($error !== '') {
                Assert::true(str_contains($output, $error));
            }

            $contents = (string) file_get_contents($file);
            Assert::true(str_contains($contents, '"event":"TaskStarted"'));

            if ($failure === 'closed stderr') {
                Assert::same(self::snapshot($file)['contents'] ?? null, $contents);

                return;
            }

            $header = TaskEventCodec::decode(explode("\n", $contents, 2)[0]);
            \assert($header instanceof Header && $header->location !== null);
            $start = "◆ TRACE #1 Started from {$header->location}\n◆ TRACE #1 Writing JSONL to {$file}\n";
            Assert::true(str_contains($output, $start));

            $url = 'file://' . implode('/', array_map(rawurlencode(...), explode('/', $file)));
            $message = $failure === ''
                ? "◆ TRACE #1 Open in Studio → {$url}.html\n"
                : "◆ TRACE #1 Saved JSONL to {$file}\n";
            Assert::same(substr_count($output, $message), 1);
            Assert::true(str_ends_with($output, $message));

            if ($failure === '') {
                Assert::same(self::snapshot($file)['contents'] ?? null, $contents);
            } else {
                Assert::false(is_file($file . '.html'));
            }
        } finally {
            @unlink($file);

            if ($failure === 'timeout') {
                @unlink($file . '.config/php.ini');
                @rmdir($file . '.config');
            }

            if ($failure === 'blocked destination') {
                @rmdir($file . '.html');
            } else {
                @unlink($file . '.html');
            }
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function snapshot(string $file): array
    {
        $html = (string) file_get_contents($file . '.html');
        $pattern = '~<script type="application/json" id="trace-data">(.*?)</script>~s';
        Assert::same(preg_match($pattern, $html, $data), 1);
        $snapshot = json_decode($data[1] ?? '', associative: true);
        \assert(\is_array($snapshot));

        return $snapshot;
    }
}
