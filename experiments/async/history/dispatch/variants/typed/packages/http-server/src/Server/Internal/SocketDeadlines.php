<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Group;
use Thesis\Async\Internal\Steps;
use Thesis\Async\Internal\Suspension;
use Thesis\Io\WriteFailed;
use Thesis\Net\Socket;
use Thesis\Net\SocketClosed;
use Time\Duration;
use function Thesis\Async\checkpoint;
use function Thesis\Async\delay;
use function Thesis\Async\now;

/**
 * Socket operations with the same timeout expire in the order they began.
 *
 * @internal
 */
final class SocketDeadlines
{
    /**
     * @var array<int, array{Duration, Socket}> keyed by operation, as writes on the same socket may overlap
     */
    private array $waiting = [];

    /**
     * The listener keeps the group alive until all socket operations finish.
     * A strong link here would connect every pending read to every child in the group.
     *
     * @var \WeakReference<Group>
     */
    private readonly \WeakReference $group;

    private bool $running = false;

    public function __construct(
        Group $group,
        private readonly Duration $timeout,
    ) {
        $this->group = \WeakReference::create($group);
    }

    /**
     * @param positive-int $max
     * @return ?non-empty-string null at EOF or when the socket's idle wait expires
     */
    public function read(Socket $socket, int $max): ?string
    {
        return Steps::blocking($this->readSteps($socket, $max));
    }

    /**
     * @param positive-int $max
     * @return \Generator<int, Suspension, null, ?non-empty-string>
     */
    public function readSteps(Socket $socket, int $max): \Generator
    {
        $contended = $this->waiting !== [];

        if (!$contended) {
            checkpoint();
        }

        $key = $this->start($socket, now());

        try {
            if ($contended) {
                // Serve other ready clients while this one receives the response and sends its next request.
                checkpoint();
            }

            // read() already tries the socket once before waiting for readability.
            return yield from $socket->readSteps($max);
        } catch (SocketClosed $error) {
            // expire() removes the socket before closing it. A close by another owner still propagates.
            if (\array_key_exists($key, $this->waiting)) {
                throw $error;
            }

            return null;
        } finally {
            unset($this->waiting[$key]);
        }
    }

    public function write(Socket $socket, string $bytes): void
    {
        $start = now();
        $sent = $socket->tryWrite($bytes);

        if ($sent === \strlen($bytes)) {
            return;
        }

        $key = null;

        try {
            $key = $this->start($socket, $start);
            $socket->write(substr($bytes, $sent));
        } catch (SocketClosed $error) {
            if (\array_key_exists($key, $this->waiting)) {
                throw $error;
            }

            throw new WriteFailed('The response write did not complete in time.', previous: $error);
        } catch (\Throwable $error) {
            if ($sent > 0) {
                $socket->close();
            }

            throw $error;
        } finally {
            if ($key !== null) {
                unset($this->waiting[$key]);
            }
        }
    }

    private function start(Socket $socket, Duration $start): int
    {
        if (!$this->running) {
            $group = $this->group->get();
            \assert($group !== null);
            $group->daemon($this->expire(...), label: 'HTTP socket deadlines');
            $this->running = true;
        }

        $this->waiting[] = [$start, $socket];

        return array_key_last($this->waiting);
    }

    private function expire(): void
    {
        try {
            while (($first = array_first($this->waiting)) !== null) {
                $elapsed = now()->sub($first[0]);

                if ($elapsed < $this->timeout) {
                    // The oldest operation may finish while we sleep. Look up the oldest remaining operation on wake.
                    unset($first);
                    delay($this->timeout->sub($elapsed));

                    continue;
                }

                /** @var int the queue still holds $first */
                $key = array_key_first($this->waiting);
                unset($this->waiting[$key]);
                $first[1]->close();
            }
        } finally {
            $this->running = false;
        }
    }
}
