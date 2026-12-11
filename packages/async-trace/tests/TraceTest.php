<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\async;
use function Thesis\Async\Trace\Tests\thrown;
use function Thesis\exceptionally;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class TraceTest
{
    public function recordsToTheChosenFileAndReturnsTheCallbacksResult(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);

        try {
            $line = __LINE__ + 1;
            Assert::same(trace(static fn() => async(static fn() => 42), path: $file, history: false), 42);
            $contents = file_get_contents($file . '.jsonl');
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
            Assert::same($snapshot['name'] ?? null, basename($file) . '.jsonl');
            Assert::same($snapshot['contents'] ?? null, $contents);
            Assert::same($snippet[$line] ?? null, $lines[$line - 1]);
        } finally {
            unlink($file);
            @unlink($file . '.jsonl');
            unlink($file . '.html');
        }
    }

    public function snapshotPreservesARecordWithInvalidFields(): void
    {
        $file = exceptionally(static fn() => tempnam(sys_get_temp_dir(), 'record-test-'));
        $record = '{"event":"TaskBodyEnded","taskId":1,"at":"0","error":{"class":"","message":"","file":"","line":0}}';

        try {
            exceptionally(static fn() => file_put_contents($file, $record));
            Internal\HtmlRecording::save(path: $file, html: $file . '.html', deadline: null, mount: null);
            Assert::same(self::snapshot($file)['contents'] ?? null, $record);
        } finally {
            @unlink($file);
            @unlink($file . '.html');
        }
    }

    #[DataSet(['/my checkout'])]
    #[DataSet(['/my checkout:'])]
    public function stopsRecordingBeforeTheNextTask(string $mount): void
    {
        $file = tempnam(sys_get_temp_dir(), 'record-test-');
        \assert($file !== false);

        try {
            $line = __LINE__ + 1;
            $tracing = startTracing($file, history: false, mount: $mount);
            async(static fn() => 1);
            $tracing->stop();
            $contents = file_get_contents($file . '.jsonl');
            \assert($contents !== false);
            $header = TaskEventCodec::decode(explode("\n", $contents, 2)[0]);
            \assert($header instanceof Header);
            Assert::same($header->location?->file, __FILE__);
            Assert::same($header->location->line, $line);
            Assert::true(str_contains($contents, '"outcome":"Returned"'));
            Assert::same(self::snapshot($file)['contents'] ?? null, $contents);
            Assert::same(self::snapshot($file)['mount'] ?? null, ['host' => '/my checkout', 'local' => getcwd()]);
            async(static fn() => 2);
            $tracing->stop();
            Assert::same(file_get_contents($file . '.jsonl'), $contents);
        } finally {
            @unlink($file);
            @unlink($file . '.jsonl');
            @unlink($file . '.html');
        }
    }

    public function createsSeparateRecordingsUnderTheWorkingDirectory(): void
    {
        $cwd = getcwd();
        \assert($cwd !== false);
        $entry = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $configured = getenv('THESIS_TRACE_PATH');
        $history = getenv('THESIS_TRACE_HISTORY');
        $directory = sys_get_temp_dir() . '/record-test-' . bin2hex(random_bytes(8));
        mkdir($directory);

        try {
            chdir($directory);
            mkdir('.playground');
            touch('.playground/race.php');
            $_SERVER['SCRIPT_FILENAME'] = '.playground/race.php';
            putenv('THESIS_TRACE_HISTORY');
            trace(static fn() => 42, path: './var/traces/custom/run');
            Assert::same(file_get_contents('var/traces/.gitignore'), "*\n");
            file_put_contents('var/traces/.gitignore', "*.jsonl\n");

            putenv('THESIS_TRACE_PATH=');
            trace(static fn() => async(static fn() => 42));

            Assert::same(file_get_contents('var/traces/.gitignore'), "*.jsonl\n");
            $snapshots = glob('var/traces/.playground/*.html');
            \assert($snapshots !== false);
            Assert::same($snapshots, ['var/traces/.playground/race.html']);
            $previous = file_get_contents('var/traces/.playground/race.html');
            $outer = startTracing();
            $inner = startTracing();
            Assert::same(file_get_contents('var/traces/.playground/race.html'), $previous);
            $journals = glob('var/traces/.playground/*.jsonl');
            Assert::same($journals, ['var/traces/.playground/race.1.jsonl', 'var/traces/.playground/race.jsonl']);
            $inner->stop();
            Assert::true(file_get_contents('var/traces/.playground/race.html') !== $previous);
            async(static fn() => 42);
            $outer->stop();
            Assert::same(file_get_contents('var/traces/.playground/race.1.jsonl'), '');
            $contents = (string) file_get_contents('var/traces/.playground/race.jsonl');
            Assert::true(str_contains($contents, '"outcome":"Returned"'));
            Assert::same(glob('var/traces/.playground/*.html'), $snapshots);

            putenv('THESIS_TRACE_HISTORY=1');
            trace(static fn() => async(static fn() => 42));
            trace(static fn() => async(static fn() => 42));
            putenv('THESIS_TRACE_HISTORY');
            putenv('THESIS_TRACE_PATH=x');
            trace(static fn() => async(static fn() => 42));
            Assert::true(str_contains((string) file_get_contents('x.html'), 'id="trace-data"'));
            putenv('THESIS_TRACE_PATH=custom/a/x.html');
            trace(static fn() => async(static fn() => 42));
            Assert::true(str_contains((string) file_get_contents('custom/a/x.html.html'), 'id="trace-data"'));

            Assert::true(str_contains((string) file_get_contents('custom/a/x.html.jsonl'), '"outcome":"Returned"'));

            putenv('THESIS_TRACE_HISTORY=1');
            startTracing(path: 'overrides/jobs', history: false)->stop();
            Assert::true(is_file('overrides/jobs.html'));
            trace(static fn() => 42, path: 'overrides/jobs', history: true);
            $overrides = glob('overrides/jobs.????-??-??T??-??-??.html');
            \assert($overrides !== false);
            Assert::same(\count($overrides), 1);

            trace(static fn() => async(static fn() => 42));
            $historyFiles = glob('custom/a/x.html.????-??-??T??-??-??.jsonl');
            \assert($historyFiles !== false);
            Assert::same(\count($historyFiles), 1);

            foreach ($historyFiles as $file) {
                $html = substr($file, 0, -\strlen('.jsonl')) . '.html';
                Assert::true(str_contains((string) file_get_contents($html), 'id="trace-data"'));
            }

            $archived = startTracing(path: 'overrides/same', history: true);
            async(static fn() => 42);
            $active = glob('overrides/same.*.jsonl');
            \assert($active !== false && isset($active[0]));
            $before = file_get_contents($active[0]);
            $stem = basename($active[0], '.jsonl');
            \assert($stem !== '');
            startTracing(path: 'overrides/' . $stem, history: false)->stop();
            Assert::same(file_get_contents($active[0]), $before);
            $archived->stop();

            putenv('THESIS_TRACE_HISTORY');
            putenv('THESIS_TRACE_PATH=custom/');
            trace(static fn() => async(static fn() => 42));
            Assert::true(is_file('custom/.playground/race.html'));

            putenv('THESIS_TRACE_PATH=' . $directory . '/absolute');
            trace(static fn() => async(static fn() => 42));
            Assert::true(is_file('absolute.html'));

            $files = glob('var/traces/.playground/race.????-??-??T*.jsonl');
            \assert($files !== false);
            Assert::same(\count($files), 2);

            foreach ($files as $file) {
                $pattern = '/^race\.\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}(?:-\d+)?\.jsonl$/D';
                Assert::same(preg_match($pattern, basename($file)), 1);
                $html = substr($file, 0, -\strlen('.jsonl')) . '.html';
                Assert::same(fileperms($html) & 0o077, 0);
                Assert::true(str_contains((string) file_get_contents($html), 'id="trace-data"'));
                Assert::same(fileperms($file) & 0o077, 0);
                Assert::true(str_contains((string) file_get_contents($file), '"outcome":"Returned"'));
            }
        } finally {
            if ($entry === null) {
                unset($_SERVER['SCRIPT_FILENAME']);
            } else {
                $_SERVER['SCRIPT_FILENAME'] = $entry;
            }
            chdir($cwd);

            putenv($history === false ? 'THESIS_TRACE_HISTORY' : 'THESIS_TRACE_HISTORY=' . $history);
            putenv($configured === false ? 'THESIS_TRACE_PATH' : 'THESIS_TRACE_PATH=' . $configured);

            $entries = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);

            foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::CHILD_FIRST) as $entryFile) {
                \assert($entryFile instanceof \SplFileInfo);

                if ($entryFile->isDir()) {
                    rmdir($entryFile->getPathname());
                } else {
                    unlink($entryFile->getPathname());
                }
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
            Assert::same(thrown(static fn() => trace($run, $file, history: false)), $error);
            Assert::true(str_contains((string) file_get_contents($file . '.jsonl'), '"outcome":"Failed"'));
        } finally {
            unlink($file);
            @unlink($file . '.jsonl');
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
            putenv('THESIS_TRACE_MOUNT=/host project:' . sys_get_temp_dir());
            $run = static fn() => Thesis\Async\async(static fn() => eval($argv[3]));
            if ($argv[4] === 'standalone') {
                Thesis\Async\Trace\startTracing($argv[2], history: false);
                $run();
            } else {
                Thesis\Async\Trace\trace($run, $argv[2], history: false);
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

            $contents = (string) file_get_contents($file . '.jsonl');
            Assert::true(str_contains($contents, '"event":"TaskStarted"'));

            if ($failure === 'closed stderr') {
                Assert::same(self::snapshot($file)['contents'] ?? null, $contents);

                return;
            }

            $header = TaskEventCodec::decode(explode("\n", $contents, 2)[0]);
            \assert($header instanceof Header && $header->location !== null);
            $hostFile = '/host project/' . basename($file);
            $onHost = "◆ TRACE #1 JSONL file on host: {$hostFile}.jsonl\n";
            $start = "◆ TRACE #1 Started from {$header->location}\n◆ TRACE #1 Writing JSONL to {$file}.jsonl\n{$onHost}";
            Assert::true(str_contains($output, $start));

            $url = 'file://' . implode('/', array_map(rawurlencode(...), explode('/', $hostFile)));
            $message = $failure === ''
                ? "◆ TRACE #1 Open in Studio → {$url}.html\n"
                : "◆ TRACE #1 Saved JSONL to {$file}.jsonl\n{$onHost}";
            Assert::same(substr_count($output, $message), 1);
            Assert::true(str_ends_with($output, $message));

            if ($failure === '') {
                $expectedMap = ['host' => '/host project', 'local' => sys_get_temp_dir()];
                Assert::same(self::snapshot($file)['mount'] ?? null, $expectedMap);
                Assert::same(self::snapshot($file)['contents'] ?? null, $contents);
            } else {
                Assert::false(is_file($file . '.html'));
            }
        } finally {
            @unlink($file);
            @unlink($file . '.jsonl');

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
