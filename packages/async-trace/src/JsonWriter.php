<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Psr\Clock\ClockInterface;
use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Async\Event\TaskCancellationRequested;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Event\TaskEvent;
use Thesis\Async\Event\TaskResumed;
use Thesis\Async\Event\TaskStarted;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Dispatcher\Subscriber;
use Thesis\SourceLocation\Location;
use Thesis\Time\WallClock;
use Time\Duration;

/**
 * Writes every event of `Thesis\Async\Event` to a stream as a line of JSON: `new Dispatcher([$writer])`.
 * The first line contains the format, version, schema URL and wall-clock start.
 * The values, the errors and the tasks are formatted at once, nothing of an event is kept.
 *
 * It writes synchronously, as a listener of `observe()` must: the stream is blocking (a file, `php://stderr`),
 * a non-blocking one loses what it cannot take at once. A line it could not write is counted in {@see $lost},
 * a listener must not throw.
 *
 * @api
 */
final class JsonWriter implements Subscriber
{
    public const string VERSION = '0.1.0';

    /**
     * The lines it could not write, the header included.
     *
     * @var non-negative-int
     */
    public private(set) int $lost = 0;

    /**
     * The first event: `at` of every line is the nanoseconds since it.
     */
    private ?Duration $firstEventAt = null;

    /**
     * @param resource $stream a blocking stream open for writing
     * @param ClockInterface $clock the wall clock of `startedAt` in the header: the time of the first event
     */
    public function __construct(
        private readonly mixed $stream,
        private readonly ClockInterface $clock = new WallClock(),
        private readonly ?Location $location = null,
    ) {}

    public function listeners(): iterable
    {
        yield $this->onTaskCreated(...);
        yield $this->onTaskStarted(...);
        yield $this->onTaskSuspended(...);
        yield $this->onTaskResumed(...);
        yield $this->onTaskCancellationRequested(...);
        yield $this->onTaskBodyEnded(...);
        yield $this->onTaskEnded(...);
    }

    private function onTaskCreated(TaskCreated $event): void
    {
        $this->write($event);
    }

    private function onTaskStarted(TaskStarted $event): void
    {
        $this->write($event);
    }

    private function onTaskSuspended(TaskSuspended $event): void
    {
        $this->write($event);
    }

    private function onTaskResumed(TaskResumed $event): void
    {
        $this->write($event);
    }

    private function onTaskCancellationRequested(TaskCancellationRequested $event): void
    {
        $this->write($event);
    }

    private function onTaskBodyEnded(TaskBodyEnded $event): void
    {
        $this->write($event);
    }

    private function onTaskEnded(TaskEnded $event): void
    {
        $this->write($event);
    }

    private function write(TaskEvent $event): void
    {
        try {
            if ($this->firstEventAt === null) {
                $header = new Header($this->clock->now()->format('Y-m-d\TH:i:s.uP'), $this->location);
                $this->writeLine(TaskEventCodec::encode($header));
                $this->firstEventAt = $event->at;
            }

            $this->writeLine(TaskEventCodec::encode($event, firstEventAt: $this->firstEventAt));
        } catch (\InvalidArgumentException) {
            ++$this->lost;
        }
    }

    private function writeLine(string $line): void
    {
        $line .= "\n";
        $length = \strlen($line);
        $written = 0;

        while ($written < $length) {
            // A failure is counted, not reported: the warning would go to the error handler of the program.
            $sent = @fwrite($this->stream, substr($line, $written));

            if ($sent === false || $sent === 0) {
                ++$this->lost;

                return;
            }

            $written += $sent;
        }
    }
}
