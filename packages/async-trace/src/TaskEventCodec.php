<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Thesis\Async\Event;
use Thesis\Async\Trace\Internal\Describe;
use Thesis\SourceLocation\CallSite;
use Thesis\SourceLocation\Location;
use Time\Duration;
use Time\TimeException;
use function Thesis\Time\fromNsString;
use function Thesis\Time\isZero;
use function Thesis\Time\toNsString;
use const Thesis\Time\ZERO_DURATION;

/**
 * @api
 */
final readonly class TaskEventCodec
{
    /**
     * Pass the first event's loop time as $firstEventAt when encoding live events.
     *
     * @throws \InvalidArgumentException if the elapsed time is negative
     */
    public static function encode(Header|Event\TaskEvent $event, Duration $firstEventAt = ZERO_DURATION): string
    {
        $value = match (true) {
            $event instanceof Header => $event,
            $event instanceof Event\TaskCreated => self::encodeTaskCreated($event, $firstEventAt),
            $event instanceof Event\TaskStarted => self::encodeTaskStarted($event, $firstEventAt),
            $event instanceof Event\TaskSuspended => self::encodeTaskSuspended($event, $firstEventAt),
            $event instanceof Event\TaskResumed => self::encodeTaskResumed($event, $firstEventAt),
            $event instanceof Event\TaskCancellationRequested => self::encodeTaskCancellationRequested($event, $firstEventAt),
            $event instanceof Event\TaskBodyEnded => self::encodeTaskBodyEnded($event, $firstEventAt),
            $event instanceof Event\TaskEnded => self::encodeTaskEnded($event, $firstEventAt),
        };

        return json_encode(
            value: $value,
            flags: JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    private static function elapsed(Duration $at, Duration $firstEventAt): string
    {
        if (!isZero($firstEventAt)) {
            $at = $at->sub($firstEventAt);
        }

        if ($at->negative) {
            throw new \InvalidArgumentException('Expected a nonnegative elapsed time.');
        }

        return toNsString($at);
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskCreated(Event\TaskCreated $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskCreated',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
            'parent' => $event->parent,
            'daemon' => $event->daemon,
            'label' => $event->label,
            'limit' => $event->limit === null ? null : toNsString($event->limit),
            'location' => $event->location === null ? null : self::locationFields($event->location),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskStarted(Event\TaskStarted $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskStarted',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskSuspended(Event\TaskSuspended $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskSuspended',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
            'callSite' => $event->callSite === null ? null : [
                'function' => $event->callSite->function,
                'class' => $event->callSite->class,
                'file' => $event->callSite->location->file,
                'line' => $event->callSite->location->line,
            ],
            'target' => $event->target,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskResumed(Event\TaskResumed $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskResumed',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskCancellationRequested(Event\TaskCancellationRequested $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskCancellationRequested',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
            'cause' => $event->cause->name,
            'by' => $event->by,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskBodyEnded(Event\TaskBodyEnded $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskBodyEnded',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
            'error' => self::errorFields($event->error),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encodeTaskEnded(Event\TaskEnded $event, Duration $firstEventAt): array
    {
        return [
            'event' => 'TaskEnded',
            'taskId' => $event->taskId,
            'at' => self::elapsed($event->at, $firstEventAt),
            'outcome' => $event->outcome->name,
            'error' => self::errorFields($event->error),
        ];
    }

    /**
     * @return array{file: string, line: int}
     */
    private static function locationFields(Location $location): array
    {
        return ['file' => $location->file, 'line' => $location->line];
    }

    /**
     * @return ?array{class: string, message: string, file: string, line: int}
     */
    private static function errorFields(?\Throwable $error): ?array
    {
        return $error === null ? null : [
            'class' => Describe::errorClass($error),
            'message' => $error->getMessage(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ];
    }

    /**
     * Event times are relative to the first observed event.
     *
     * @throws \JsonException if the line contains invalid JSON
     * @throws \InvalidArgumentException if the header or event is invalid or its durations exceed the range of Time\Duration
     */
    public static function decode(string $line): Header|Event\TaskEvent
    {
        $fields = json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR);

        if (!\is_array($fields)) {
            throw new \InvalidArgumentException('Expected a trace header or task event object.');
        }

        return match ($fields['event'] ?? null) {
            'TaskCreated' => self::decodeTaskCreated($fields),
            'TaskStarted' => self::decodeTaskStarted($fields),
            'TaskSuspended' => self::decodeTaskSuspended($fields),
            'TaskResumed' => self::decodeTaskResumed($fields),
            'TaskCancellationRequested' => self::decodeTaskCancellationRequested($fields),
            'TaskBodyEnded' => self::decodeTaskBodyEnded($fields),
            'TaskEnded' => self::decodeTaskEnded($fields),
            null => self::decodeHeader($fields),
            default => throw new \InvalidArgumentException('Unknown trace event.'),
        };
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeHeader(array $fields): Header
    {
        $location = \array_key_exists('location', $fields) ? self::location($fields['location']) : null;
        unset($fields['location']);

        if (\count($fields) !== 4 || ($fields['format'] ?? null) !== 'thesis/async-trace'
            || ($fields['version'] ?? null) !== JsonWriter::VERSION || ($fields['$schema'] ?? null) !== Header::SCHEMA
            || !\is_string($fields['startedAt'] ?? null)) {
            throw new \InvalidArgumentException('Invalid trace header.');
        }

        return new Header($fields['startedAt'], $location);
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskCreated(array $fields): Event\TaskCreated
    {
        if (\count($fields) !== 8
            || !\array_key_exists('parent', $fields)
            || !\is_bool($fields['daemon'] ?? null)
            || !\array_key_exists('label', $fields)
            || $fields['label'] === ''
            || ($fields['label'] !== null && !\is_string($fields['label']))
            || !\array_key_exists('limit', $fields)
            || !\array_key_exists('location', $fields)) {
            throw new \InvalidArgumentException('Invalid TaskCreated fields.');
        }

        return new Event\TaskCreated(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
            parent: $fields['parent'] === null ? null : self::positiveInt($fields['parent']),
            daemon: $fields['daemon'],
            label: $fields['label'],
            limit: $fields['limit'] === null ? null : self::duration($fields['limit'], signed: true),
            location: $fields['location'] === null ? null : self::location($fields['location']),
        );
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskStarted(array $fields): Event\TaskStarted
    {
        if (\count($fields) !== 3) {
            throw new \InvalidArgumentException('Invalid TaskStarted fields.');
        }

        return new Event\TaskStarted(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
        );
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskSuspended(array $fields): Event\TaskSuspended
    {
        if (\count($fields) !== 5
            || !\array_key_exists('callSite', $fields)
            || !\array_key_exists('target', $fields)) {
            throw new \InvalidArgumentException('Invalid TaskSuspended fields.');
        }

        return new Event\TaskSuspended(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
            callSite: $fields['callSite'] === null ? null : self::callSite($fields['callSite']),
            target: $fields['target'] === null ? null : self::positiveInt($fields['target']),
        );
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskResumed(array $fields): Event\TaskResumed
    {
        if (\count($fields) !== 3) {
            throw new \InvalidArgumentException('Invalid TaskResumed fields.');
        }

        return new Event\TaskResumed(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
        );
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskCancellationRequested(array $fields): Event\TaskCancellationRequested
    {
        if (\count($fields) !== 5
            || !\array_key_exists('by', $fields)) {
            throw new \InvalidArgumentException('Invalid TaskCancellationRequested fields.');
        }

        return new Event\TaskCancellationRequested(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
            cause: self::cause($fields['cause'] ?? null),
            by: $fields['by'] === null ? null : self::positiveInt($fields['by']),
        );
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskBodyEnded(array $fields): Event\TaskBodyEnded
    {
        if (\count($fields) !== 4
            || !\array_key_exists('error', $fields)) {
            throw new \InvalidArgumentException('Invalid TaskBodyEnded fields.');
        }

        return new Event\TaskBodyEnded(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
            error: $fields['error'] === null ? null : self::error($fields['error']),
        );
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function decodeTaskEnded(array $fields): Event\TaskEnded
    {
        if (\count($fields) !== 5
            || !\array_key_exists('error', $fields)) {
            throw new \InvalidArgumentException('Invalid TaskEnded fields.');
        }

        return new Event\TaskEnded(
            taskId: self::positiveInt($fields['taskId'] ?? null),
            at: self::duration($fields['at'] ?? null, signed: false),
            outcome: self::outcome($fields['outcome'] ?? null),
            error: $fields['error'] === null ? null : self::error($fields['error']),
        );
    }

    private static function cause(mixed $name): Event\CancelCause
    {
        return match ($name) {
            'Handle' => Event\CancelCause::Handle,
            'CancelChildren' => Event\CancelCause::CancelChildren,
            'Parent' => Event\CancelCause::Parent,
            'ChildFailure' => Event\CancelCause::ChildFailure,
            'Deadline' => Event\CancelCause::Deadline,
            'DaemonsAfterTasks' => Event\CancelCause::DaemonsAfterTasks,
            default => throw new \InvalidArgumentException('Unknown task cause.'),
        };
    }

    private static function outcome(mixed $name): Event\Outcome
    {
        return match ($name) {
            'Returned' => Event\Outcome::Returned,
            'Failed' => Event\Outcome::Failed,
            'Cancelled' => Event\Outcome::Cancelled,
            default => throw new \InvalidArgumentException('Unknown task outcome.'),
        };
    }

    private static function location(mixed $fields): Location
    {
        if (!\is_array($fields) || \count($fields) !== 2
            || !\is_string($fields['file'] ?? null) || $fields['file'] === '') {
            throw new \InvalidArgumentException('Invalid source location.');
        }

        return Location::of($fields['file'], self::positiveInt($fields['line'] ?? null));
    }

    private static function callSite(mixed $fields): CallSite
    {
        if (!\is_array($fields) || \count($fields) !== 4 || !\array_key_exists('class', $fields)
            || ($fields['class'] !== null && (!\is_string($fields['class']) || $fields['class'] === ''))
            || !\is_string($fields['function'] ?? null)
            || $fields['function'] === '' || !\is_string($fields['file'] ?? null) || $fields['file'] === '') {
            throw new \InvalidArgumentException('Invalid recorded call site.');
        }

        return new CallSite(
            location: Location::of($fields['file'], self::positiveInt($fields['line'] ?? null)),
            function: $fields['function'],
            class: $fields['class'],
        );
    }

    private static function error(mixed $fields): CapturedError
    {
        if (!\is_array($fields) || \count($fields) !== 4 || !\is_string($fields['class'] ?? null)
            || !\is_string($fields['message'] ?? null) || !\is_string($fields['file'] ?? null)
            || !\is_int($fields['line'] ?? null)) {
            throw new \InvalidArgumentException('Invalid recorded error.');
        }

        return new CapturedError($fields['class'], $fields['message'], $fields['file'], $fields['line']);
    }

    /**
     * @return positive-int
     */
    private static function positiveInt(mixed $value): int
    {
        if (!\is_int($value) || $value < 1) {
            throw new \InvalidArgumentException('Expected a positive integer.');
        }

        return $value;
    }

    private static function duration(mixed $value, bool $signed): Duration
    {
        $pattern = $signed ? '/\A(?:0|-?[1-9][0-9]*)\z/' : '/\A(?:0|[1-9][0-9]*)\z/';

        if (!\is_string($value) || preg_match($pattern, $value) !== 1) {
            throw new \InvalidArgumentException('Expected decimal nanoseconds within the supported range.');
        }

        try {
            return fromNsString($value);
        } catch (TimeException $error) {
            throw new \InvalidArgumentException('Duration outside the supported range.', previous: $error);
        }
    }
}
