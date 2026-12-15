<?php

declare(strict_types=1);

namespace Thesis\Async\Trace;

use Testo\Assert;
use Testo\Test;
use Thesis\Async\Event\Outcome;
use Thesis\Async\Event\TaskCreated;
use Thesis\Async\Event\TaskEnded;
use Thesis\Async\Event\TaskSuspended;
use Thesis\SourceLocation\CallSite;
use Thesis\SourceLocation\Location;
use Thesis\TestoPlugin\RandomizeSchedule;
use Thesis\TestoPlugin\VirtualTime;
use function Thesis\Async\Trace\Tests\thrown;
use function Thesis\Time\ns;

#[Test]
#[VirtualTime, RandomizeSchedule]
final class TaskEventCodecTest
{
    public function readsAHeaderWithoutARecordingLocation(): void
    {
        $json = '{"format":"thesis/async-trace","version":"0.1.0","$schema":"' . Header::SCHEMA
            . '","startedAt":"2026-12-07T12:00:00Z"}';
        $header = TaskEventCodec::decode($json);
        Assert::instanceOf($header, Header::class);
        Assert::null($header->location);
        Assert::same(TaskEventCodec::encode($header), $json);
    }

    public function preservesTheDaemonFieldInRecordedTraces(): void
    {
        $json = '{"event":"TaskCreated","taskId":2,"at":"1","parent":1,"daemon":true,'
            . '"label":null,"limit":null,"location":null}';
        $event = TaskEventCodec::decode($json);
        Assert::instanceOf($event, TaskCreated::class);
        Assert::true($event->isDaemon);
        Assert::same(TaskEventCodec::encode($event), $json);
    }

    public function roundTripsSuspensionWithExactTimeAndCaller(): void
    {
        $event = new TaskSuspended(
            taskId: 7,
            at: ns(9_007_199_254_740_993),
            callSite: new CallSite(location: Location::of('/app/run.php', 12), function: 'run', class: null),
            target: 9,
        );
        $json = TaskEventCodec::encode($event);
        Assert::false(str_contains($json, "\n"));
        Assert::equals(TaskEventCodec::decode($json . "\r\n"), $event);
    }

    public function decodesFailureWithoutLoadingItsOriginalExceptionClass(): void
    {
        $json = '{"event":"TaskEnded","taskId":4,"at":"19","outcome":"Failed",'
            . '"error":{"class":"RemoteFailure","message":"closed","file":"/app/run.php","line":32}}';
        $event = TaskEventCodec::decode($json);
        Assert::instanceOf($event, TaskEnded::class);
        Assert::same($event->outcome, Outcome::Failed);
        Assert::instanceOf($event->error, CapturedError::class);
        Assert::same($event->error->class, 'RemoteFailure');
        Assert::same(TaskEventCodec::encode($event), $json);
    }

    public function rejectsMalformedRecords(): void
    {
        Assert::instanceOf(thrown(static fn() => TaskEventCodec::decode('{')), \JsonException::class);

        foreach ([
            '[]',
            '{"event":"TaskStarted","0":1,"1":"0"}',
            '{"event":"TaskSuspended","taskId":1,"at":"0","callSite":["run","/app/run.php",12],"target":null}',
            '{"event":"FutureEvent","taskId":1,"at":"0"}',
            '{"event":"TaskStarted","taskId":1,"at":0}',
            '{"event":"TaskStarted","taskId":1,"at":"00"}',
            '{"event":"TaskStarted","taskId":1,"at":"0","extra":null}',
            '{"event":"TaskSuspended","taskId":1,"at":"0","callSite":null}',
            '{"event":"TaskSuspended","taskId":1,"at":"0","callSite":null,"extra":null}',
            '{"event":"TaskEnded","taskId":1,"at":"0","outcome":"Unknown","error":null}',
            '{"event":"TaskSuspended","taskId":1,"at":"0","callSite":[],"target":null}',
            '{"event":"TaskBodyEnded","taskId":1,"at":"0","error":{"class":"Exception"}}',
            '{"event":"TaskBodyEnded","taskId":1,"at":"0","error":{"class":"","message":"","file":"","line":0}}',
            '{"format":"thesis/async-trace","version":"0.1.0","startedAt":"2026-12-07T12:00:00Z"}',
            '{"format":"thesis/async-trace","version":"0.1.0","$schema":"wrong","startedAt":"2026-12-07T12:00:00Z"}',
            '{"format":"thesis/async-trace","version":"0.1.1","startedAt":"2026-12-07T12:00:00Z"}',
        ] as $json) {
            Assert::instanceOf(thrown(static fn() => TaskEventCodec::decode($json)), \ValueError::class);
        }
    }
}
