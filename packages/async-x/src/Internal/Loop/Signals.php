<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal\Loop;

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\Watcher;
use Time\Duration;
use function Thesis\AsyncX\Internal\nextWatcherId;
use function Thesis\Time\ms;

/**
 * @internal
 */
final class Signals
{
    /**
     * @var array<string, SignalHandler>
     */
    private array $subscriptions = [];

    /**
     * @var array<int, array<int, SignalHandler>> by signal and handler id
     */
    private array $handlers = [];

    /**
     * @var array<int, (callable(): mixed)|int> handlers replaced by the first subscription
     */
    private array $previousHandlers = [];

    /**
     * @var array<int, int> caught since they were last dispatched, keyed by themselves, in the order they came
     */
    private array $caughtSignals = [];

    private ?bool $previousAsyncSignals = null;

    /**
     * The self-pipe of the signals: the handler writes a byte, so a signal just before a wait ends it.
     *
     * @var ?array{resource, resource}
     */
    private ?array $pipe = null;

    private ?Watcher $watcher = null;

    public bool $isEmpty {
        get => $this->watcher === null;
    }

    public function __construct(
        private readonly Context $poll,
    ) {}

    /**
     * Calls $handler with the signal every time the process receives it, until {@see cancel()}: instead of its
     * default action or the previous `pcntl_signal()` handler. The loop restores the previous behavior
     * after the last registered handler leaves.
     * A handler is called in {main} between the fibers, so it must not wait.
     *
     * @param positive-int $signal
     * @param \Closure(int): void $handler
     */
    public function add(int $signal, \Closure $handler): string
    {
        if (!isset($this->handlers[$signal])) {
            // First: it throws \ValueError for a number that is no signal, before anything is opened.
            /** @var callable|int $previous */
            $previous = pcntl_signal_get_handler($signal);

            if ($this->handlers === []) {
                $this->openPipe();
            }

            try {
                if (!pcntl_signal($signal, $this->catchSignal(...))) {
                    throw new \RuntimeException("Could not subscribe to signal {$signal}.");
                }
            } catch (\Throwable $error) {
                if ($this->handlers === []) {
                    $this->closePipe();
                }

                throw $error;
            }

            $this->previousHandlers[$signal] = $previous;
        }

        $handlerId = spl_object_id($handler);
        $entry = $this->handlers[$signal][$handlerId] ??= new SignalHandler($signal, $handler);
        ++$entry->subscriptions;

        $id = nextWatcherId();
        $this->subscriptions[$id] = $entry;

        return $id;
    }

    public function cancel(string $id): bool
    {
        if (!isset($this->subscriptions[$id])) {
            return false;
        }

        $entry = $this->subscriptions[$id];
        unset($this->subscriptions[$id]);
        if (--$entry->subscriptions > 0) {
            return true;
        }

        // Dropping the last reference can run a destructor that throws or subscribes again.
        $signal = $entry->signal;
        unset($this->handlers[$signal][spl_object_id($entry->callback)]);

        if (($this->handlers[$signal] ?? null) !== []) {
            return true;
        }

        unset($this->handlers[$signal], $this->caughtSignals[$signal]);
        /** @var callable|int $previous */
        $previous = $this->previousHandlers[$signal] ?? SIG_DFL;
        unset($this->previousHandlers[$signal]);
        pcntl_signal($signal, $previous);

        if ($this->handlers === []) {
            $this->closePipe();
        }

        unset($entry);

        return true;
    }

    private function openPipe(): void
    {
        error_clear_last();
        /** @var array{resource, resource}|false $pipe */
        $pipe = @stream_socket_pair(domain: STREAM_PF_UNIX, type: STREAM_SOCK_STREAM, protocol: STREAM_IPPROTO_IP);

        if ($pipe === false) {
            throw new \RuntimeException(\sprintf(
                'Failed to open the self-pipe of the signals: %s.',
                error_get_last()['message'] ?? 'unknown error',
            ));
        }

        if (!@stream_set_blocking($pipe[0], false) || !@stream_set_blocking($pipe[1], false)) {
            throw new \RuntimeException('Could not make the signal pipe non-blocking.');
        }

        $this->watcher = $this->poll->add(
            handle: new \StreamPollHandle($pipe[0]),
            events: [Event::Read],
            data: null,
        );
        $this->pipe = $pipe;
        // Asynchronous: the handler runs as soon as the signal comes, and a wait is cut short by it.
        $this->previousAsyncSignals = pcntl_async_signals(true);
    }

    private function closePipe(): void
    {
        if ($this->pipe === null) {
            return;
        }

        $this->watcher?->remove();
        $this->watcher = null;
        fclose($this->pipe[0]);
        fclose($this->pipe[1]);
        $this->pipe = null;
        pcntl_async_signals($this->previousAsyncSignals ?? false);
        $this->previousAsyncSignals = null;
        $this->caughtSignals = [];
    }

    /**
     * The handler of `pcntl_signal()`: it runs in the middle of any code, so it only takes note.
     */
    private function catchSignal(int $signal): void
    {
        $this->caughtSignals[$signal] = $signal;

        if ($this->pipe !== null) {
            // A full pipe already ends the wait: the byte is not needed then.
            @fwrite($this->pipe[1], "\0");
        }
    }

    public function owns(Watcher $watcher): bool
    {
        return $this->watcher === $watcher;
    }

    public function dispatch(bool $ready): bool
    {
        if (!$ready && $this->caughtSignals === []) {
            return false;
        }

        if ($this->pipe !== null) {
            while (($bytes = @fread($this->pipe[0], 1024)) !== false && $bytes !== '') {
                // drains the bytes of the signals caught so far
            }
        }

        foreach ($this->caughtSignals as $signal) {
            // An earlier callback can release the last subscription to another pending signal.
            if (!isset($this->caughtSignals[$signal])) {
                continue;
            }
            unset($this->caughtSignals[$signal]);
            foreach ($this->handlers[$signal] ?? [] as $handlerId => $entry) {
                if (!isset($this->handlers[$signal][$handlerId])) {
                    continue;
                }

                ($entry->callback)($signal);
            }
        }

        return true;
    }

    public function clear(): void
    {
        foreach ($this->previousHandlers as $signal => $previous) {
            pcntl_signal($signal, $previous);
        }
        $this->closePipe();
        $this->subscriptions = [];
        $this->handlers = [];
        $this->previousHandlers = [];
    }

    public function limitTimeout(?Duration $timeout): ?Duration
    {
        if ($this->isEmpty) {
            return $timeout;
        }

        // PHP can defer a signal received immediately before entering the kernel wait.
        /** @var Duration $gap */
        static $gap = ms(100);

        return min($timeout ?? $gap, $gap);
    }
}
