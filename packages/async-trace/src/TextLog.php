<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Async\Event\TaskCancellationRequested;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Event\TaskEvent;
use Thesis\Async\Event\TaskResumed;
use Thesis\Async\Event\TaskStarted;
use Thesis\Async\Event\TaskSuspended;
use Thesis\Async\Trace\Internal\Describe;
use Thesis\Async\Trace\Internal\Seconds;
use Thesis\Dispatcher\Subscriber;
use Time\Duration;
use function Thesis\Formatter\formatCallSite;

/**
 * Keeps every event of `Thesis\Async\Event` as a line of text, `<seconds> #<scope> <what>`:
 * `1 #2 suspended in Thesis\Async\delay`. On virtual time the lines are the same on every run,
 * so a test compares them with what it expects. Give it to the dispatcher: `new Dispatcher([$log])`.
 *
 * The lines stay in memory, it is for a test or a short program, not for a process that lives long.
 *
 * @api
 */
final class TextLog implements Subscriber
{
    /**
     * @var list<non-empty-string>
     */
    public private(set) array $lines = [];

    /**
     * The first event: the time of every line is the seconds since it.
     */
    private ?Duration $origin = null;

    public function listeners(): iterable
    {
        yield $this->write(...);
    }

    private function write(TaskEvent $event): void
    {
        $what = match (true) {
            $event instanceof TaskCreated => Describe::label($event) . ' in ' . self::scope($event->parent),
            $event instanceof TaskStarted => 'started',
            $event instanceof TaskSuspended => 'suspended'
                . ($event->callSite === null ? '' : ' in ' . formatCallSite($event->callSite))
                . ($event->target === null ? '' : ' waiting for #' . $event->target),
            $event instanceof TaskResumed => 'resumed',
            $event instanceof TaskCancellationRequested => 'cancel requested: ' . $event->cause->name
                . ($event->by === null ? '' : ' by #' . $event->by),
            $event instanceof TaskBodyEnded => 'body ended' . self::error($event->error),
            $event instanceof TaskEnded => strtolower($event->outcome->name) . self::error($event->error),
        };
        $this->origin ??= $event->at;
        $seconds = Seconds::format($event->at->sub($this->origin));
        $this->lines[] = \sprintf('%s #%d %s', $seconds, $event->taskId, $what);
    }

    private static function scope(?int $scope): string
    {
        return $scope === null ? 'root' : '#' . $scope;
    }

    private static function error(?\Throwable $error): string
    {
        if ($error === null) {
            return '';
        }

        $class = Describe::errorClass($error);
        $separator = strrpos($class, '\\');

        return ' with ' . ($separator === false ? $class : substr($class, $separator + 1));
    }
}
