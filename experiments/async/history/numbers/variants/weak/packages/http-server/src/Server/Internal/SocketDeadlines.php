<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Group;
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
    private static array $waiting = [];

    private readonly int $index;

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
        $this->index = spl_object_id($this);
        self::$waiting[$this->index] = [];
        $this->group = \WeakReference::create($group);
    }

    /**
     * @param positive-int $max
     * @return ?non-empty-string null at EOF or when the socket's idle wait expires
     */
    public function read(Socket $socket, int $max): ?string
    {
        $contended = self::$waiting[$this->index] !== [];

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
            return $socket->read($max);
        } catch (SocketClosed $error) {
            // expire() removes the socket before closing it. A close by another owner still propagates.
            if (\array_key_exists($key, self::$waiting[$this->index])) {
                throw $error;
            }

            return null;
        } finally {
            unset(self::$waiting[$this->index][$key]);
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
            if (\array_key_exists($key, self::$waiting[$this->index])) {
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
                unset(self::$waiting[$this->index][$key]);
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

        self::$waiting[$this->index][] = [$start, $socket];

        return array_key_last(self::$waiting[$this->index]);
    }

    private function expire(): void
    {
        try {
            while (($first = array_first(self::$waiting[$this->index])) !== null) {
                $elapsed = now()->sub($first[0]);

                if ($elapsed < $this->timeout) {
                    // The oldest operation may finish while we sleep. Look up the oldest remaining operation on wake.
                    unset($first);
                    delay($this->timeout->sub($elapsed));

                    continue;
                }

                /** @var int the queue still holds $first */
                $key = array_key_first(self::$waiting[$this->index]);
                unset(self::$waiting[$this->index][$key]);
                $first[1]->close();
            }
        } finally {
            $this->running = false;
        }
    }
    public function __destruct()
    {
        unset(self::$waiting[$this->index]);
    }
}
