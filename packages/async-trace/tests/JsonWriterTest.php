<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use JsonSchema\Validator;
use Testo\Assert;
use Testo\Test;
use Thesis\Async\Event\TaskBodyEnded;
use Thesis\Dispatcher;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use Thesis\Time\FrozenClock;
use function Thesis\Async\async;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Async\observe;
use function Thesis\Async\timeoutOr;
use function Thesis\Async\Trace\Tests\thrown;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class JsonWriterTest
{
    public function writesHeaderAndLifecycleOfTask(): void
    {
        $line = __LINE__ + 1;
        $entries = self::write(static fn() => async(static fn() => delay(sec(1)), label: 'answer'));
        Assert::same($entries, [
            [
                'format' => 'thesis/async-trace',
                'version' => '0.1.0',
                '$schema' => 'https://raw.githubusercontent.com/thesis-php/async-trace/main/resources/trace-0.1.0.schema.json',
                'startedAt' => '2026-11-17T04:38:36.250000+00:00',
            ],
            [
                'event' => 'TaskCreated',
                'taskId' => 1,
                'at' => '0',
                'parent' => null,
                'daemon' => false,
                'label' => 'answer',
                'limit' => null,
                'location' => ['file' => __FILE__, 'line' => $line],
            ],
            ['event' => 'TaskStarted', 'taskId' => 1, 'at' => '0'],
            [
                'event' => 'TaskSuspended',
                'taskId' => 1,
                'at' => '0',
                'callSite' => ['function' => 'Thesis\Async\delay', 'class' => null, 'file' => __FILE__, 'line' => $line],
                'target' => null,
            ],
            ['event' => 'TaskResumed', 'taskId' => 1, 'at' => '1000000000'],
            ['event' => 'TaskBodyEnded', 'taskId' => 1, 'at' => '1000000000', 'error' => null],
            ['event' => 'TaskEnded', 'taskId' => 1, 'at' => '1000000000', 'outcome' => 'Returned', 'error' => null],
        ]);
    }

    public function writesDeadlineAndFailure(): void
    {
        $entries = self::write(static fn() => timeoutOr(ms(1), static fn() => delay(sec(1))));
        Assert::same(self::ofEvent($entries, 'TaskCreated')[0]['limit'] ?? null, '1000000');
        Assert::same(self::ofEvent($entries, 'TaskCancellationRequested'), [[
            'event' => 'TaskCancellationRequested',
            'taskId' => 1,
            'at' => '1000000',
            'cause' => 'Deadline',
            'by' => null,
        ]]);

        $error = new \RuntimeException('boom');
        $entries = self::write(static fn() => thrown(static fn() => async(static fn() => throw $error)));
        $failure = [
            'class' => $error::class,
            'message' => 'boom',
            'file' => $error->getFile(),
            'line' => $error->getLine(),
        ];
        Assert::same(self::ofEvent($entries, 'TaskEnded'), [[
            'event' => 'TaskEnded',
            'taskId' => 1,
            'at' => '0',
            'outcome' => 'Failed',
            'error' => $failure,
        ]]);
    }

    public function schemaRejectsMalformedEvents(): void
    {
        $validator = new Validator();
        $schema = (object) ['$ref' => self::schema() . '#/$defs/Event'];

        foreach ([
            '{"event":"TaskStarted","taskId":1,"at":0}',
            '{"event":"TaskSuspended","taskId":1,"at":"0","callSite":null}',
            '{"event":"Unknown","taskId":1,"at":"0"}',
            '{"event":"TaskEnded","taskId":1,"at":"0","outcome":"Unknown","error":null}',
        ] as $line) {
            $entry = json_decode($line, flags: JSON_THROW_ON_ERROR);
            $validator->validate($entry, $schema);
            Assert::false($validator->isValid());
        }
    }

    public function replacesInvalidUtf8(): void
    {
        $entries = self::write(static fn() => async(static fn() => null, label: "bad \xFF"));

        Assert::same(array_column(self::ofEvent($entries, 'TaskCreated'), 'label'), ["bad \u{FFFD}"]);
    }

    public function countsLinesItCouldNotWriteWithoutThrowing(): void
    {
        $writer = new JsonWriter(self::memory('r'), self::clock());

        new Dispatcher([$writer])->dispatch(new TaskBodyEnded(taskId: 1, at: now(), error: null));

        Assert::same($writer->lost, 2);
    }

    public function countsFailedWritesWhenTheApplicationThrowsOnWarnings(): void
    {
        $stream = fopen(__FILE__, 'r');

        if ($stream === false) {
            throw new \LogicException('Cannot open the read-only stream.');
        }

        $writer = new JsonWriter($stream, self::clock());
        set_error_handler(static fn() => throw new \RuntimeException('Write failed.'));

        try {
            new Dispatcher([$writer])->dispatch(new TaskBodyEnded(taskId: 1, at: now(), error: null));
        } finally {
            restore_error_handler();
            fclose($stream);
        }

        Assert::same($writer->lost, 2);
    }

    public function writesRestOfLineAfterShortWrite(): void
    {
        $writer = new JsonWriter(ShortWriteStream::open(length: 7), self::clock());
        $memory = self::memory('w+');
        $at = now();

        foreach ([$writer, new JsonWriter($memory, self::clock())] as $each) {
            new Dispatcher([$each])->dispatch(new TaskBodyEnded(taskId: 1, at: $at, error: null));
        }

        rewind($memory);
        Assert::same(ShortWriteStream::$bytes, stream_get_contents($memory));
        Assert::same($writer->lost, 0);
    }

    public function countsLinesThatStreamTakesNothingOf(): void
    {
        $writer = new JsonWriter(ShortWriteStream::open(length: 0), self::clock());

        new Dispatcher([$writer])->dispatch(new TaskBodyEnded(taskId: 1, at: now(), error: null));

        Assert::same($writer->lost, 2);
    }

    /**
     * @param callable(): mixed $program
     * @return list<array<string, mixed>>
     */
    private static function write(callable $program): array
    {
        $stream = self::memory('w+');
        observe(new Dispatcher([new JsonWriter($stream, self::clock())]), $program);

        return self::read($stream);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function ofEvent(array $entries, string $event): array
    {
        return array_values(array_filter($entries, static fn(array $entry) => ($entry['event'] ?? null) === $event));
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

    private static function schema(): string
    {
        return 'file://' . \dirname(__DIR__) . '/resources/trace-0.1.0.schema.json';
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

        $validator = new Validator();
        $lines = explode("\n", substr($contents, 0, -1));

        foreach ($lines as $index => $line) {
            $entry = json_decode($line, flags: JSON_THROW_ON_ERROR);
            $encoded = TaskEventCodec::encode(TaskEventCodec::decode($line));
            Assert::equals(json_decode($encoded, flags: JSON_THROW_ON_ERROR), $entry);

            $definition = $index === 0 ? 'Header' : 'Event';
            $validator->validate($entry, (object) ['$ref' => self::schema() . '#/$defs/' . $definition]);
            Assert::same($validator->getErrors(), []);
        }

        /** @var non-empty-list<array<string, mixed>> */
        return array_map(
            static fn(string $line) => json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR),
            $lines,
        );
    }
}
