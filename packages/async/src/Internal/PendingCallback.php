<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

use Io\Poll\Event;

/**
 * Keep the callback cancellable even after the loop has moved a stream notification to the ready queue.
 *
 * @internal
 */
final class PendingCallback
{
    /**
     * @param \Closure(): void $callback
     */
    public static function queue(\Closure $callback): self
    {
        $pending = new self($callback);
        LOOP->queue($pending->notify(...));

        return $pending;
    }

    /**
     * @param resource $stream
     * @param Event::Read|Event::ReadHangUp $event
     * @param \Closure(): void $callback
     */
    public static function watchStream(mixed $stream, Event $event, \Closure $callback, bool $unbuffered): self
    {
        $pending = new self($callback);
        $pending->id = LOOP->watchStream($stream, $event, $pending->notify(...), $unbuffered);

        return $pending;
    }

    public bool $isPending {
        get => $this->callback !== null;
    }

    private ?string $id = null;

    /**
     * @var (\Closure(): void)|null
     */
    private ?\Closure $callback;

    /**
     * @param \Closure(): void $callback
     */
    private function __construct(\Closure $callback)
    {
        $this->callback = $callback;
    }

    private function notify(): void
    {
        $callback = $this->callback;
        $this->callback = null;
        $this->id = null;

        if ($callback !== null) {
            $callback();
        }
    }

    public function cancel(): void
    {
        if ($this->id !== null) {
            LOOP->cancel($this->id);
            $this->id = null;
        }

        $this->callback = null;
    }
}
