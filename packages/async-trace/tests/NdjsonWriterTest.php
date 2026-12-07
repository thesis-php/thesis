<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Async\Event\TaskEvent;
use Thesis\Dispatcher;
use Thesis\Time\FrozenClock;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\observe;
use function Thesis\Async\timeoutOr;
use function Thesis\Async\Trace\Tests\thrown;
use function Thesis\Async\Trace\Tests\unheardEvents;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class NdjsonWriterTest
{
    public function writesHeaderAndLifecycleOfTask(): void
    {
        $line = __LINE__ + 1;
        $records = self::write(static fn() => async(static fn() => delay(sec(1)), name: 'answer'));
        Assert::same($records, [
            ['format' => 'thesis/async-trace', 'version' => '0.1.0', 'start' => '2026-11-17T04:38:36.250000+00:00'],
            [
                'event' => 'TaskCreated',
                'taskId' => 1,
                'at' => '0',
                'parent' => null,
                'daemon' => false,
                'name' => 'answer',
                'limit' => null,
                'location' => ['file' => __FILE__, 'line' => $line],
            ],
            ['event' => 'TaskStarted', 'taskId' => 1, 'at' => '0'],
            [
                'event' => 'TaskSuspended',
                'taskId' => 1,
                'at' => '0',
                'caller' => ['callee' => 'Thesis\Async\delay', 'file' => __FILE__, 'line' => $line],
                'target' => null,
            ],
            ['event' => 'TaskResumed', 'taskId' => 1, 'at' => '1000000000'],
            ['event' => 'TaskBodyEnded', 'taskId' => 1, 'at' => '1000000000', 'error' => null],
            ['event' => 'TaskEnded', 'taskId' => 1, 'at' => '1000000000', 'outcome' => 'Returned', 'error' => null],
        ]);
    }

    public function writesDeadlineAndFailure(): void
    {
        $records = self::write(static fn() => timeoutOr(ms(1), static fn() => delay(sec(1))));
        Assert::same(self::ofEvent($records, 'TaskCreated')[0]['limit'] ?? null, '1000000');
        Assert::same(self::ofEvent($records, 'TaskCancellationRequested'), [[
            'event' => 'TaskCancellationRequested',
            'taskId' => 1,
            'at' => '1000000',
            'cause' => 'Deadline',
            'by' => null,
        ]]);

        $error = new \RuntimeException('boom');
        $records = self::write(static fn() => thrown(static fn() => async(static fn() => throw $error)));
        $failure = [
            'class' => $error::class,
            'message' => 'boom',
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ];
        Assert::same(self::ofEvent($records, 'TaskEnded'), [[
            'event' => 'TaskEnded',
            'taskId' => 1,
            'at' => '0',
            'outcome' => 'Failed',
            'error' => $failure,
        ]]);
    }

    public function replacesInvalidUtf8(): void
    {
        $records = self::write(static fn() => async(static fn() => null, name: "bad \xFF"));

        Assert::same(array_column(self::ofEvent($records, 'TaskCreated'), 'name'), ["bad \u{FFFD}"]);
    }

    public function takesNoEventOfNewerAsyncItDoesNotKnow(): void
    {
        $dispatcher = new Dispatcher([new NdjsonWriter(self::memory('w+'), self::clock())]);

        Assert::false($dispatcher->listens(TaskEvent::class));
    }

    public function listensToEveryEventOfAsync(): void
    {
        Assert::same(unheardEvents(new NdjsonWriter(self::memory('w+'), self::clock())), []);
    }

    public function countsLinesItCouldNotWriteWithoutThrowing(): void
    {
        $writer = new NdjsonWriter(self::memory('r'), self::clock());

        new Dispatcher([$writer])->dispatch(new TaskBodyEnded(id: 1, at: now(), error: null));

        Assert::same($writer->lost, 2);
    }

    public function writesRestOfLineAfterShortWrite(): void
    {
        $writer = new NdjsonWriter(ShortWriteStream::open(length: 7), self::clock());
        $memory = self::memory('w+');
        $at = now();

        foreach ([$writer, new NdjsonWriter($memory, self::clock())] as $each) {
            new Dispatcher([$each])->dispatch(new TaskBodyEnded(id: 1, at: $at, error: null));
        }

        rewind($memory);
        Assert::same(ShortWriteStream::$bytes, stream_get_contents($memory));
        Assert::same($writer->lost, 0);
    }

    public function countsLinesThatStreamTakesNothingOf(): void
    {
        $writer = new NdjsonWriter(ShortWriteStream::open(length: 0), self::clock());

        new Dispatcher([$writer])->dispatch(new TaskBodyEnded(id: 1, at: now(), error: null));

        Assert::same($writer->lost, 2);
    }

    /**
     * @param callable(): mixed $program
     * @return list<array<string, mixed>>
     */
    private static function write(callable $program): array
    {
        $stream = self::memory('w+');
        observe(new Dispatcher([new NdjsonWriter($stream, self::clock())]), $program);

        return self::read($stream);
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private static function ofEvent(array $records, string $event): array
    {
        return array_values(array_filter($records, static fn(array $record) => ($record['event'] ?? null) === $event));
    }

    /**
     * @param 'r'|'w+' $mode
     * @return resource
     */
    private static function memory(string $mode): mixed
    {
        $stream = fopen('php://memory', $mode);

        if ($stream === false) {
            throw new \LogicException('Cannot open php://memory.');
        }

        return $stream;
    }

    private static function clock(): FrozenClock
    {
        return new FrozenClock(new \DateTimeImmutable('2026-11-17T04:38:36.25+00:00'));
    }

    /**
     * @param resource $stream
     * @return list<array<string, mixed>>
     */
    private static function read(mixed $stream): array
    {
        rewind($stream);
        $contents = stream_get_contents($stream);
        Assert::string($contents);
        Assert::true(str_ends_with($contents, "\n"));

        /** @var non-empty-list<array<string, mixed>> */
        return array_map(
            static fn(string $line) => json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR),
            explode("\n", substr($contents, 0, -1)),
        );
    }
}
