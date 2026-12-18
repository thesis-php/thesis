<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Server\Internal\Connection;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Http\Server\Stub\TimedReader;
use Thesis\Io\Reader;
use Thesis\Io\WriteFailed;
use Thesis\Testo\RandomizeSchedule;
use Thesis\Testo\VirtualTime;
use function Thesis\Async\delay;
use function Thesis\Async\now;
use function Thesis\Http\serverContext;
use function Thesis\Http\thrown;
use function Thesis\Http\withoutResponseDate;
use function Thesis\Time\ms;
use function Thesis\Time\sec;

#[Test]
final class ConnectionLimitsTest
{
    public function eventsShareTheRejectedRequestWithoutReadingItsBody(): void
    {
        foreach ([413 => '100-continue', 417 => 'unsupported'] as $status => $expect) {
            $started = $ended = null;
            $onStart = static function (Event\RequestStarted $event) use (&$started) {
                $started = $event->request;
            };
            $onEnd = static function (Event\RequestEnded $event) use (&$ended) {
                $ended = $event;
            };
            $head = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 2\r\nExpect: {$expect}\r\n\r\n";
            $output = new RecordingWriter();
            $connection = new Connection(
                input: new Reader\Bytes($head),
                output: $output,
                config: new Config('/test.sock', maxBodyBytes: $status === 413 ? 1 : 2),
                requestStarted: new Dispatcher([$onStart]),
                requestEnded: new Dispatcher([$onEnd]),
            );
            $connection->run(
                context: serverContext(),
                handler: static fn() => throw new \LogicException('Rejected request reached the handler.'),
            );

            \assert($ended instanceof Event\RequestEnded);
            Assert::same($ended->request, $started);
            Assert::same($ended->request->headers->get('expect'), $expect);
            Assert::same($ended->status, $status);
            Assert::same($ended->response?->status, $status);
            Assert::true($ended->isResponseWritten);
            Assert::string($output->bytes)->startsWith("HTTP/1.1 {$status} ");
        }
    }

    #[VirtualTime, RandomizeSchedule]
    public function appliesTheMinimumRateOnlyWhileWaitingForInput(): void
    {
        foreach ([10 => 408, 2 => 200] as $rate => $status) {
            $input = new TimedReader([
                [null, "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\nConnection: close\r\n\r\n"],
                [ms(500), 'a'],
                [ms(500), 'b'],
                [ms(500), 'c'],
            ]);
            $output = new RecordingWriter();
            $connection = new Connection($input, $output, new Config('/test.sock', minBodyBytesPerSecond: $rate));
            $connection->run(serverContext(), static function (Request $request) {
                foreach ($request->body->getIterator(1) as $chunk) {
                    delay(sec(10));
                }

                return new Response();
            });
            Assert::string($output->bytes)->startsWith("HTTP/1.1 {$status} ");
        }
    }

    #[VirtualTime, RandomizeSchedule]
    public function eachKeepAliveRequestStartsWithItsOwnRateAllowance(): void
    {
        $head = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 1\r\n\r\n";
        $input = new TimedReader([
            [null, $head],
            [ms(750), 'a'],
            [null, $head],
            [ms(750), 'b'],
        ]);
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock', minBodyBytesPerSecond: 10));

        $connection->run(serverContext(), static fn(Request $request) => Response::text($request->body->readBytes()));

        Assert::same(substr_count($output->bytes, 'HTTP/1.1 200 OK'), 2);
    }

    #[VirtualTime, RandomizeSchedule]
    public function headDeadlineCoversMultipleReads(): void
    {
        $input = new TimedReader([
            [sec(2), "GET / HTTP/1.1\r\n"],
            [sec(2), "Host: local\r\n\r\n"],
        ]);
        $output = new RecordingWriter();
        $start = now();

        $status = null;
        $observe = static function (Event\RequestHeadRejected $event) use ($output, &$status) {
            $status = $event->status;
            Assert::same($output->writes, 0);
        };
        $dispatcher = new Dispatcher([$observe]);

        $connection = new Connection(
            input: $input,
            output: $output,
            config: new Config('/test.sock', headTimeout: sec(3)),
            dispatcher: $dispatcher,
        );
        $connection->run(
            context: serverContext(),
            handler: static fn() => throw new \LogicException('An incomplete head must not reach the handler.'),
        );

        Assert::same($status, 408);
        Assert::equals(now()->sub($start), sec(3));
        Assert::string($output->bytes)->startsWith('HTTP/1.1 408 ');
    }

    #[VirtualTime, RandomizeSchedule]
    public function bodyIdleDeadlineRestartsWhenBytesArrive(): void
    {
        $input = new TimedReader([
            [null, "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 2\r\nConnection: close\r\n\r\n"],
            [sec(2), 'a'],
            [sec(2), 'b'],
        ]);
        $output = new RecordingWriter();
        $start = now();

        $connection = new Connection($input, $output, new Config('/test.sock', bodyIdleTimeout: sec(3)));
        $connection->run(serverContext(), static function (Request $request) {
            Assert::same($request->body->readBytes(), 'ab');

            return new Response();
        });

        Assert::equals(now()->sub($start), sec(4));
        Assert::string($output->bytes)->startsWith('HTTP/1.1 200 ');
    }

    #[VirtualTime, RandomizeSchedule]
    public function bodyIdleExpiryReturnsRequestTimeout(): void
    {
        $input = new TimedReader([
            [null, "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 1\r\n\r\n"],
            [sec(2), 'a'],
        ]);
        $output = new RecordingWriter();

        $connection = new Connection($input, $output, new Config('/test.sock', bodyIdleTimeout: sec(1)));
        $connection->run(serverContext(), static function (Request $request) {
            $request->body->readBytes();

            return new Response();
        });

        Assert::string($output->bytes)->startsWith('HTTP/1.1 408 ');
    }

    #[VirtualTime, RandomizeSchedule]
    public function zeroWriteTimeoutAllowsOnlyImmediateWrites(): void
    {
        $head = "GET / HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n";
        $config = new Config('/test.sock', writeTimeout: sec(0));
        $output = new RecordingWriter();
        $connection = new Connection(new Reader\Bytes($head), $output, $config);
        $connection->run(serverContext(), static fn() => new Response());
        Assert::string($output->bytes)->startsWith('HTTP/1.1 200 ');

        $start = now();
        $connection = new Connection(new Reader\Bytes($head), new RecordingWriter(sec(1)), $config);

        $error = thrown(static fn() => $connection->run(serverContext(), static fn() => new Response()));
        Assert::instanceOf($error, WriteFailed::class);
        Assert::same($error->getMessage(), 'The response write did not complete in time.');
        Assert::equals(now(), $start);
    }

    #[VirtualTime, RandomizeSchedule]
    public function slowResponseWriteFails(): void
    {
        $input = new Reader\Bytes("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $output = new RecordingWriter(sec(2));

        Expect::exception(WriteFailed::class)->withMessage('The response write did not complete in time.');

        $connection = new Connection($input, $output, new Config('/test.sock', writeTimeout: sec(1)));
        $connection->run(serverContext(), static fn() => new Response());
    }

    #[VirtualTime, RandomizeSchedule]
    public function idleConnectionClosesWhileWaitingForNextRequest(): void
    {
        $input = new TimedReader([
            [null, "GET / HTTP/1.1\r\nHost: local\r\n\r\n"],
            [sec(2), 'G'],
        ]);
        $output = new RecordingWriter();
        $start = now();

        $connection = new Connection($input, $output, new Config('/test.sock', idleTimeout: sec(1)));
        $connection->run(serverContext(), static fn() => new Response());

        Assert::equals(now()->sub($start), sec(1));
        Assert::same(withoutResponseDate($output->bytes), "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
    }

    public function rejectsAMethodThatConsumesTheHeadLimit(): void
    {
        $output = new RecordingWriter();
        $connection = new Connection(
            input: new Reader\Bytes(str_repeat('A', 128)),
            output: $output,
            config: new Config('/test.sock', maxHeadBytes: 64),
        );
        $connection->run(
            context: serverContext(),
            handler: static fn() => throw new \LogicException('Oversized method reached the handler.'),
        );

        Assert::string($output->bytes)->startsWith('HTTP/1.1 501 ');
    }

    public function headLimitIncludesTheFinalEmptyLine(): void
    {
        $head = "GET / HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n";

        foreach ([\strlen($head) - 1 => 431, \strlen($head) => 200, \strlen($head) + 1 => 200] as $limit => $status) {
            $output = new RecordingWriter();

            $connection = new Connection(
                input: new Reader\Bytes($head),
                output: $output,
                config: new Config('/test.sock', maxHeadBytes: $limit),
            );
            $connection->run(serverContext(), static fn() => new Response());

            Assert::string($output->bytes)->startsWith("HTTP/1.1 {$status} ");
        }
    }

    public function limitCountsChunkDataAndAllowsTrailersAtTheBoundary(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
            . "2\r\nab\r\n0\r\nX-End: yes\r\n\r\n";

        foreach ([1 => 413, 2 => 200, 3 => 200] as $limit => $status) {
            $output = new RecordingWriter();

            $connection = new Connection(
                input: new Reader\Bytes($wire),
                output: $output,
                config: new Config('/test.sock', maxBodyBytes: $limit),
            );
            $connection->run(serverContext(), static function (Request $request) {
                $body = '';

                foreach ($request->body->getIterator(2) as $chunk) {
                    $body .= $chunk;
                }

                Assert::same($body, 'ab');
                Assert::same($request->body->trailers()->get('x-end'), 'yes');

                return new Response();
            });

            Assert::string($output->bytes)->startsWith("HTTP/1.1 {$status} ");
        }
    }

    public function rejectsOversizedFixedBodyBeforeContinue(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 2\r\nExpect: 100-continue\r\n\r\n";
        $output = new RecordingWriter();

        $connection = new Connection(new Reader\Bytes($wire), $output, new Config('/test.sock', maxBodyBytes: 1));
        $connection->run(
            context: serverContext(),
            handler: static fn() => throw new \LogicException('An oversized body must not reach the handler.'),
        );

        Assert::string($output->bytes)->startsWith('HTTP/1.1 413 ');
    }

    public function bufferedChunkRespectsBothBodyLimits(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nab\r\n0\r\n\r\n";

        foreach ([1 => 413, 2 => 200] as $limit => $status) {
            $output = new RecordingWriter();
            $config = new Config('/test.sock', maxBodyBytes: $limit);
            $connection = new Connection(new Reader\Bytes($wire), $output, $config);
            $connection->run(serverContext(), static fn(Request $request) => new Response(
                body: $request->body->readBytes(limit: 2),
            ));

            Assert::string($output->bytes)->startsWith("HTTP/1.1 {$status} ");
        }

        $output = new RecordingWriter();
        $connection = new Connection(new Reader\Bytes($wire), $output, new Config('/test.sock'));
        $connection->run(serverContext(), static function (Request $request) {
            Assert::instanceOf(thrown(static fn() => $request->body->readBytes(limit: 1)), \OverflowException::class);
            Assert::instanceOf(thrown(static fn() => $request->body->readBytes()), \LogicException::class);

            return new Response();
        });

        Assert::string($output->bytes)->contains('Connection: close');
    }

    public function defaultAllowsMoreThanAThousandRequestsOnOneConnection(): void
    {
        $wire = "GET / HTTP/1.1\r\nHost: local\r\n\r\n";
        $output = new RecordingWriter();

        $connection = new Connection(new Reader\Bytes(str_repeat($wire, 1001)), $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn() => new Response());

        Assert::same(substr_count($output->bytes, 'HTTP/1.1 200 OK'), 1001);
        Assert::string($output->bytes)->notContains('Connection: close');
    }

    public function requestLimitClosesBeforeDispatchingBufferedRequest(): void
    {
        $wire = "GET / HTTP/1.1\r\nHost: local\r\n\r\n";
        $output = new RecordingWriter();

        $connection = new Connection(
            input: new Reader\Bytes(str_repeat($wire, 3)),
            output: $output,
            config: new Config('/test.sock', maxRequestsPerConnection: 2),
        );
        $connection->run(serverContext(), static fn() => new Response());

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n"
            . "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }
}
