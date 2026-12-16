<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Mutex;
use Thesis\Io\Stream;
use Thesis\Process;
use Thesis\Process\Exited;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\shield;
use function Thesis\Async\throwIfCancelled;
use function Thesis\Time\ms;

final readonly class FileWorker
{
    private Mutex $lock;

    public function __construct(private Stream $socket)
    {
        $this->lock = new Mutex();
    }

    public function call(string $op, int $id = 0, int $offset = 0, int $length = 0, int $pause = 0): string
    {
        $command = json_encode([$op, $id, $offset, $length, $pause], JSON_THROW_ON_ERROR) . "\n";

        // Once a command is sent, drain its complete reply before giving the socket to another fiber.
        return $this->lock->synchronized(fn() => shield(function () use ($command) {
            $this->socket->write($command);
            $header = $this->receive(5);
            $length = unpack('Nlength', substr($header, 1))['length'];
            $bytes = $this->receive($length);
            if ($header[0] === '-') {
                throw new RuntimeException($bytes);
            }
            return $bytes;
        }));
    }

    public function withFile(callable $consume): mixed
    {
        $file = json_decode($this->call('open'), true, flags: JSON_THROW_ON_ERROR);
        try {
            throwIfCancelled();
            return $consume($file);
        } finally {
            shield(fn() => $this->call('close', $file['id']));
        }
    }

    public function read(int $id, int $offset, int $length, int $pause = 0): string
    {
        $bytes = $this->call('read', $id, $offset, $length, $pause);
        throwIfCancelled();
        return $bytes;
    }

    private function receive(int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $bytes .= $this->socket->read($length - strlen($bytes)) ?? throw new RuntimeException('Worker disconnected.');
        }
        return $bytes;
    }
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$path = tempnam(sys_get_temp_dir(), 'thesis-worker-');
try {
    file_put_contents($path, 'old contents');
    async(function (Group $group) use ($path) {
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $socket = new Stream($parent);
        try {
            $process = Process::start($group, [PHP_BINARY, __DIR__ . '/worker.php', $path], descriptors: [3 => $child]);
        } finally {
            fclose($child);
        }
        $worker = new FileWorker($socket);
        try {
            $worker->withFile(function ($old) use ($worker, $path) {
                file_put_contents($path . '.next', 'new file');
                rename($path . '.next', $path);
                $worker->withFile(function ($new) use ($worker, $old) {
                    check($old['inode'] !== $new['inode'] && $old['size'] === 12 && $new['size'] === 8, 'Wrong metadata');
                    check($worker->read($new['id'], 0, 8) === 'new file', 'Wrong new contents');
                    check($worker->read($old['id'], 4, 8) === 'contents', 'Lost original file');
                });
            });

            $started = new Deferred();
            $task = $group->task(fn() => $worker->withFile(function ($file) use ($worker, $started) {
                $started->complete(true);
                $worker->read($file['id'], 0, 8, pause: 50_000);
                throw new RuntimeException('Cancellation was lost.');
            }));
            $started->await();
            delay(ms(5));
            $task->cancel();
            try {
                $task->await();
                throw new RuntimeException('Expected cancellation.');
            } catch (Cancelled|Thesis\Async\TaskCancelled) {
            }
            check($worker->call('count') === '0', 'File leaked after cancellation');
            check($worker->withFile(fn($f) => $worker->read($f['id'], 0, 8)) === 'new file', 'Worker reuse failed');
            echo "Atomic replacement, cancellation, zero live handles and worker reuse passed.\n";

            $payload = random_bytes(4 * 1024 * 1024);
            file_put_contents($path, $payload);
            foreach ([4096, 65536, 262144] as $chunk) {
                $samples = [];
                for ($round = 0; $round < 11; ++$round) {
                    foreach ($round % 2 ? ['worker', 'direct'] : ['direct', 'worker'] as $mode) {
                        $received = '';
                        $start = hrtime(true);
                        if ($mode === 'direct') {
                            $file = fopen($path, 'rb');
                            while (!feof($file)) {
                                $received .= fread($file, $chunk);
                            }
                            fclose($file);
                        } else {
                            $worker->withFile(function ($file) use ($worker, $chunk, &$received) {
                                for ($offset = 0; $offset < $file['size']; $offset += strlen($bytes)) {
                                    $bytes = $worker->read($file['id'], $offset, min($chunk, $file['size'] - $offset));
                                    check($bytes !== '', 'Early EOF');
                                    $received .= $bytes;
                                }
                            });
                        }
                        $elapsed = (hrtime(true) - $start) / 1e6;
                        check($received === $payload, 'Payload mismatch');
                        if ($round > 0) {
                            $samples[$mode][] = $elapsed;
                        }
                    }
                }
                foreach ($samples as $mode => $times) {
                    sort($times);
                    printf("%d KiB %s median %.2f ms\n", $chunk / 1024, $mode, ($times[4] + $times[5]) / 2);
                }
            }
        } finally {
            $socket->close();
        }
        $status = $process->awaitExit();
        check($status instanceof Exited && $status->code === 0, 'Worker failed to exit cleanly');
    });
} finally {
    if (file_exists($path . '.next')) {
        unlink($path . '.next');
    }
    unlink($path);
}
