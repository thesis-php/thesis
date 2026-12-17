<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Cancelled;
use Thesis\Dispatcher;
use Thesis\Http\Body\Chunks;
use Thesis\Http\BodyReader;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\ContentDecoder;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Internal\Connection;
use Thesis\Http\Server\Stub\CallbackDecoder;
use Thesis\Http\Server\Stub\CallbackErrorHandler;
use Thesis\Http\Server\Stub\ContinueReader;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Http\Server\Stub\StubBodyReader;
use Thesis\Http\Server\Stub\TextErrorHandler;
use Thesis\Http\Status;
use Thesis\Io\ReadFailed;
use Thesis\Io\StringReader;
use Thesis\Io\WriteFailed;
use Thesis\Suppressed;
use function Thesis\Http\serverContext;
use function Thesis\Http\thrown;
use function Thesis\Http\withoutResponseDate;

#[Test]
final class ExchangeTest
{
    public function sendsMultipleChoicesWithABodyForConnect(): void
    {
        $input = new StringReader("CONNECT example.test:443 HTTP/1.1\r\nHost: example.test:443\r\n\r\n");
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock', maxRequestsPerConnection: 1));
        $connection->run(serverContext(), static fn() => new Response(Status::MULTIPLE_CHOICES, body: 'choices'));

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 300 Multiple Choices\r\nContent-Length: 7\r\nConnection: close\r\n\r\nchoices",
        );
    }

    public function continuesBeforeEchoReadsTheBody(): void
    {
        $output = new RecordingWriter();
        $input = new ContinueReader($output);

        $connection = new Connection($input, $output, new Config('/test.sock', maxRequestsPerConnection: 1));
        $connection->run(serverContext(), static function (Request $request) use ($output) {
            Assert::same(actual: $output->bytes, expected: '');

            return $request->echo();
        });

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 100 Continue\r\n\r\n"
                . "HTTP/1.1 200 OK\r\nContent-Length: 3\r\nConnection: close\r\n\r\nabc",
        );
    }

    public function continuesBeforeAResponseThatReadsTheRequestBodyAfterAPrefix(): void
    {
        $output = new RecordingWriter();
        $input = new ContinueReader($output);

        $connection = new Connection($input, $output, new Config('/test.sock', maxRequestsPerConnection: 1));
        $connection->run(
            context: serverContext(),
            handler: static fn(Request $request) => new Response(body: new Chunks(static function () use ($request) {
                yield '!';
                yield from $request->body;
            })),
        );

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 100 Continue\r\n\r\n"
                . "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
                . "1\r\n!\r\n3\r\nabc\r\n0\r\n\r\n",
        );
    }

    public function rejectsABrokenEchoBeforeSendingItsFinalHead(): void
    {
        $input = new StringReader(
            bytes: "POST / HTTP/1.1\r\nHost: local\r\nExpect: 100-continue\r\nTransfer-Encoding: chunked\r\n\r\n"
                . "z\r\n0\r\n\r\n",
        );
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock'));

        $connection->run(serverContext(), static fn(Request $request) => $request->echo());

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 100 Continue\r\n\r\n"
                . "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function keepsACommittedErrorResponseFromAcceptingTheRequestBody(): void
    {
        $input = new StringReader(
            bytes: "POST / HTTP/1.1\r\nHost: local\r\nExpect: 100-continue\r\nContent-Length: 3\r\n\r\nabc",
        );
        $output = new RecordingWriter();
        $connection = new Connection($input, $output, new Config('/test.sock'));

        $error = thrown(static fn() => $connection->run(
            context: serverContext(),
            handler: static fn(Request $request) => new Response(
                status: Status::BAD_REQUEST,
                body: new Chunks(static function () use ($request) {
                    yield '!';
                    yield from $request->body;
                }),
            ),
        ));

        Assert::instanceOf($error, ReadFailed::class);
        Assert::same(
            actual: $error->getPrevious()?->getMessage(),
            expected: 'The final response has started without accepting the request body.',
        );
        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 400 Bad Request\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n1\r\n!\r\n",
        );
    }

    public function rejectsWithoutReadingAnExpectedBody(): void
    {
        $output = new RecordingWriter();
        $input = new ContinueReader($output);

        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn() => new Response(Status::FORBIDDEN));

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function ignoresContinueInHttp10(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("POST / HTTP/1.0\r\nExpect: 100-continue\r\nContent-Length: 3\r\n\r\nabc");

        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn(Request $request) => $request->echo());

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.0 200 OK\r\nContent-Length: 3\r\n\r\nabc",
        );
    }

    public function closesForABufferedBodyWithPendingContinueOrChunkedFraming(): void
    {
        foreach ([
            "Expect: 100-continue\r\nContent-Length: 3\r\n\r\nabc",
            "Transfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n",
        ] as $body) {
            $output = new RecordingWriter();
            $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\n{$body}");
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $connection->run(serverContext(), static fn() => new Response());

            Assert::same(
                actual: withoutResponseDate($output->bytes),
                expected: "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
            );
        }
    }

    public function skipsOnlyTheUnclaimedBufferedBodyBeforeTheNextRequest(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader(
            bytes: "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\nabc"
                . "GET /next HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n",
        );
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $first = null;
        $connection->run(
            context: serverContext(),
            handler: static function (Request $request) use (&$first) {
                $first ??= $request;

                return new Response(body: $request->uri->getRawPath());
            },
        );

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\n/"
                . "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\n/next",
        );
        Assert::instanceOf($first, Request::class);
        Assert::instanceOf(thrown($first->body->readBytes(...)), \LogicException::class);
    }

    public function advertisesClosureWhenOnlyPartOfTheUnreadBodyIsBuffered(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\na");

        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn() => new Response());

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function leavesBufferedInputForAStreamingResponse(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader(
            bytes: "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\nabc"
                . "GET /next HTTP/1.1\r\nHost: local\r\nConnection: close\r\n\r\n",
        );
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(
            context: serverContext(),
            handler: static fn(Request $request) => $request->method === 'POST'
                ? new Response(body: new Chunks($request->body))
                : new Response(),
        );

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n"
                . "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function rejectsAnUnsupportedExpectationWithoutCallingTheHandler(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\nExpect: custom\r\nContent-Length: 3\r\n\r\n");

        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn() => throw new \LogicException('Unexpected request.'));

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 417 Expectation Failed\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function rejectsAnUnknownCodingBeforePreparingOrDecodingTheBody(): void
    {
        $output = new RecordingWriter();
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Encoding: unknown, custom\r\nContent-Length: 3\r\n\r\nabc";
        $bytes = null;
        $started = static function (Event\RequestStarted $event) use (&$bytes) {
            $bytes = $event->request->body->readBytes();
        };
        $connection = new Connection(
            input: new StringReader($wire),
            output: $output,
            config: new Config('/test.sock'),
            requestStarted: new Dispatcher([$started]),
        );
        $decoder = new CallbackDecoder(['custom'], static fn() => throw new \LogicException('Unexpected decoding.'));

        $connection->run(
            context: serverContext(),
            handler: static fn() => throw new \LogicException('Unexpected request.'),
            decoders: new Codings([$decoder]),
        );

        Assert::same($bytes, '');
        Assert::string($output->bytes)->startsWith('HTTP/1.1 415 ');
    }

    #[DataSet([true])]
    #[DataSet([false])]
    public function closesTheCurrentBodyWhenBuildingANewDecoderFails(bool $badContent): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Encoding: inner, outer\r\nContent-Length: 3\r\n\r\nabc";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));
        $body = new StubBodyReader(new StringReader('abc'), size: 3);
        $failure = $badContent ? new DecodingFailed('Decoded body is too large.', Status::CONTENT_TOO_LARGE)
            : new ReadFailed('Decoder failed.');
        $decoders = new Codings([
            new CallbackDecoder(['inner'], static fn() => throw $failure),
            new CallbackDecoder(['outer'], static fn() => $body),
        ]);
        $run = static fn() => $connection->run(
            context: serverContext(),
            handler: static fn() => throw new \LogicException('Unexpected request.'),
            decoders: $decoders,
        );

        if ($badContent) {
            $run();

            Assert::string($output->bytes)->startsWith('HTTP/1.1 413 ');
        } else {
            Assert::same(thrown($run), $failure);
            Assert::same($output->bytes, '');
        }

        Assert::true($body->isClosed);
    }

    public function aBufferedRequestHandsItsFixedLengthReaderToTheResponse(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\nabc";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));

        $connection->run(serverContext(), static function (Request $request) {
            $body = $request->body->takeReader();
            Assert::instanceOf($body, FixedLengthReader::class);

            return new Response(body: $body);
        });

        Assert::string($output->bytes)->endsWith("\r\n\r\nabc");
    }

    public function sendsTheHeadBeforeReadingANonEchoStreamingResponse(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\nabc";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));
        $body = new StubBodyReader(new StringReader('x'), size: 1);
        $body->isBuffered = false;

        $connection->run(serverContext(), static fn() => new Response(body: $body));

        Assert::same($output->writes, 2);
        Assert::string($output->bytes)->endsWith("\r\n\r\nx");
    }

    public function closesTheConnectionWhenTheHandlerRejectsAMalformedBody(): void
    {
        $wire = "GET /first HTTP/1.1\r\nHost: local\r\n\r\nGET /next HTTP/1.1\r\nHost: local\r\n\r\n";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));

        $connection->run(serverContext(), static fn(Request $request) => $request->uri->getRawPath() === '/first'
            ? throw new MalformedMessage('Malformed request body.')
            : new Response());

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    /**
     * @param 100|200 $status
     */
    #[DataSet(['GET /', 100])]
    #[DataSet(['CONNECT example.test:443', 200])]
    public function rejectsAHandlerResponseThatDoesNotEndTheExchange(string $target, int $status): void
    {
        $wire = "{$target} HTTP/1.1\r\nHost: example.test:443\r\n\r\n";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));

        $error = thrown(static fn() => $connection->run(serverContext(), static fn() => new Response($status)));

        Assert::instanceOf($error, \ValueError::class);
        Assert::same($error->getMessage(), 'The handler must return a final response without a protocol switch.');
        Assert::string($output->bytes)->startsWith('HTTP/1.1 500 ');
    }

    public function closesAfterAHandlerStopsReadingChunks(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\nabc"
            . "GET /next HTTP/1.1\r\nHost: local\r\n\r\n");
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static function (Request $request) {
            foreach ($request->body->getIterator(1) as $chunk) {
                Assert::same($chunk, 'a');
                break;
            }
            Assert::instanceOf(thrown($request->body->readBytes(...)), \LogicException::class);

            return new Response();
        });
        Assert::same(substr_count($output->bytes, 'HTTP/1.1'), 1);
        Assert::string($output->bytes)->contains("Connection: close\r\n");
    }

    public function rejectsATruncatedBodyBeforeTheFinalHead(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\na");

        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static function (Request $request) {
            $request->body->readBytes();

            return new Response();
        });

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function stopsWritingWhenTheEchoFailsAfterTheFinalHead(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("POST / HTTP/1.1\r\nHost: local\r\nContent-Length: 3\r\n\r\na");
        Expect::exception(ReadFailed::class);

        try {
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $connection->run(serverContext(), static fn(Request $request) => $request->echo());
        } finally {
            Assert::same(
                actual: withoutResponseDate($output->bytes),
                expected: "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\na",
            );
        }
    }

    public function reportsAnUnsupportedVersionWithoutCallingTheHandler(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("GET / HTTP/7.1\r\nHost: local\r\n\r\n");

        $connection = new Connection($input, $output, new Config('/test.sock'));
        $connection->run(serverContext(), static fn() => throw new \LogicException('Unexpected request.'));

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 505 HTTP Version Not Supported\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    public function rejectsAResponseWhoseBodyWasAlreadySent(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader(str_repeat("GET / HTTP/1.1\r\nHost: local\r\n\r\n", 2));
        $response = new Response(body: 'ok');
        Expect::exception(\LogicException::class);

        try {
            $events = [];
            $onEnd = static function (Event\RequestEnded $event) use (&$events) {
                $events[] = $event->response?->status;
            };
            $connection = new Connection(
                input: $input,
                output: $output,
                config: new Config('/test.sock'),
                requestEnded: new Dispatcher([$onEnd]),
            );
            $connection->run(serverContext(), static fn() => $response->withStatus(Status::OK));
        } finally {
            Assert::same($events, [Status::OK, Status::INTERNAL_SERVER_ERROR]);
            Assert::same(
                actual: withoutResponseDate($output->bytes),
                expected: "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok"
                    . self::defaultErrorResponse(),
            );
        }
    }

    public function attachesErrorHandlerAndFallbackWriteFailuresInOrder(): void
    {
        $write = new WriteFailed('Write failed.');
        $output = new RecordingWriter(failure: $write);
        $input = new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $error = new \RuntimeException('Handler failed.');
        $render = new \RuntimeException('Rendering failed.');
        $context = new Context(new CallbackErrorHandler(static fn() => throw $render), new Dispatcher());

        Assert::same(thrown(static fn() => $connection->run($context, static fn() => throw $error)), $error);
        Assert::true(Suppressed::all($error) === [$render, $write]);
    }

    #[DataSet([false])]
    #[DataSet([true])]
    public function preservesTheErrorWriteOutcomeWhenBodyCleanupFails(bool $writeFails): void
    {
        $outcomes = [];
        $onEnd = static function (Event\RequestEnded $event) use (&$outcomes) {
            $outcomes[] = $event->isResponseWritten;
        };
        $write = $writeFails ? new WriteFailed('Write failed.') : null;
        $output = new RecordingWriter(failure: $write);
        $connection = new Connection(
            input: new StringReader("HEAD / HTTP/1.1\r\nHost: local\r\n\r\n"),
            output: $output,
            config: new Config('/test.sock'),
            requestEnded: new Dispatcher([$onEnd]),
        );
        $cleanup = new \RuntimeException('Cleanup failed.');
        $body = new Chunks(static function () use ($cleanup) {
            try {
                yield 'body';
            } finally {
                throw $cleanup;
            }
        });
        $body->read(1);
        $errorHandler = new CallbackErrorHandler(static fn(int $status) => new Response($status, body: $body));
        $context = new Context($errorHandler, new Dispatcher());
        $error = new \RuntimeException('Handler failed.');
        Assert::same(thrown(static fn() => $connection->run($context, static fn() => throw $error)), $error);

        Assert::same($outcomes, [!$writeFails]);

        if ($write === null) {
            Assert::string($output->bytes)->startsWith('HTTP/1.1 500 ');
            Assert::true(Suppressed::all($error) === [$cleanup]);
        } else {
            Assert::true(Suppressed::all($error) === [$write, $cleanup]);
        }
    }

    public function closesTheResponseBodyEvenWhenTheRequestIsHead(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("HEAD / HTTP/1.1\r\nHost: local\r\n\r\n");
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $body = new StubBodyReader(new StringReader('body'), size: 4);

        $connection->run(serverContext(), static fn() => new Response(body: $body));

        Assert::true($body->isClosed);
        Assert::same(withoutResponseDate($output->bytes), "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\n");
    }

    public function closesTheErrorBodyWhenFormattingItsHeadersFails(): void
    {
        $output = new RecordingWriter();
        $ended = null;
        $onEnd = static function (Event\RequestEnded $event) use (&$ended) {
            $ended = $event;
        };
        $connection = new Connection(
            input: new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n"),
            output: $output,
            config: new Config('/test.sock'),
            requestEnded: new Dispatcher([$onEnd]),
        );
        $body = new StubBodyReader(new StringReader('body'), size: 4);
        $handler = new CallbackErrorHandler(static fn(int $status) => new Response(
            status: $status,
            headers: ['transfer-encoding' => 'chunked'],
            body: $body,
        ));
        $context = new Context($handler, new Dispatcher());
        $failure = new \RuntimeException('Handler failed.');

        Assert::same(thrown(static fn() => $connection->run($context, static fn() => throw $failure)), $failure);
        Assert::true($body->isClosed);
        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
        Assert::instanceOf($ended, Event\RequestEnded::class);
        Assert::same($ended->response?->headers->toArray(), []);
    }

    public function preventsErrorHandlersFromStartingAnExpectedUpload(): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nExpect: 100-continue\r\nContent-Length: 3\r\n\r\nabc";
        $output = new RecordingWriter();
        $connection = new Connection(new StringReader($wire), $output, new Config('/test.sock'));
        $handler = new CallbackErrorHandler(static function (int $status, Request $request) {
            $request->body->readBytes();

            return new Response($status, body: 'error');
        });
        $context = new Context($handler, new Dispatcher());
        $failure = new \RuntimeException('Handler failed.');

        Assert::same(thrown(static fn() => $connection->run($context, static fn() => throw $failure)), $failure);
        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
    }

    #[DataSet([false])]
    #[DataSet([true])]
    public function propagatesCancellationWithoutWritingAnErrorResponse(bool $duringErrorHandling): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        $connection = new Connection($input, $output, new Config('/test.sock'));
        $cancellation = new Cancelled();
        $failure = $duringErrorHandling ? new \RuntimeException('Handler failed.') : $cancellation;
        $handler = new CallbackErrorHandler(static fn() => throw $cancellation);
        $context = new Context($handler, new Dispatcher());

        $error = thrown(static fn() => $connection->run($context, static fn() => throw $failure));

        Assert::same($error, $cancellation);
        Assert::same($output->bytes, '');
    }

    #[DataSet([false])]
    #[DataSet([true])]
    public function closesTheDecodedBodyBeforeDispatchingRequestEnded(bool $takeReader): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Encoding: custom\r\nContent-Length: 1\r\n\r\nx";
        $body = new StubBodyReader(new StringReader('x'), size: 1);
        $closedAtEnd = null;
        $onEnd = static function (Event\RequestEnded $event) use ($body, &$closedAtEnd) {
            $closedAtEnd = $body->isClosed;
        };
        $connection = new Connection(
            input: new StringReader($wire),
            output: new RecordingWriter(),
            config: new Config('/test.sock'),
            requestEnded: new Dispatcher([$onEnd]),
        );
        $connection->run(
            context: serverContext(),
            handler: static function (Request $request) use ($takeReader, $body) {
                if ($takeReader) {
                    Assert::same($request->body->takeReader(), $body);
                }

                return new Response(Status::NO_CONTENT);
            },
            decoders: new Codings([new CallbackDecoder(['custom'], static fn() => $body)]),
        );

        Assert::true($closedAtEnd);
    }

    public function reportsACompletedWriteWhenRequestBodyCleanupFails(): void
    {
        $outcomes = [];
        $request = null;
        $onEnd = static function (Event\RequestEnded $event) use (&$outcomes, &$request) {
            $outcomes[] = [$event->status, $event->isResponseWritten];
            $request = $event->request;
        };
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Encoding: custom\r\nContent-Length: 1\r\n\r\nx";
        $connection = new Connection(
            input: new StringReader($wire),
            output: new RecordingWriter(),
            config: new Config('/test.sock'),
            requestEnded: new Dispatcher([$onEnd]),
        );
        $decoder = new class implements ContentDecoder {
            public array $names {
                get => ['custom'];
            }

            public function decode(BodyReader $body, int $maxDecodedBytes): BodyReader
            {
                $chunks = (static function () use ($body) {
                    try {
                        while (($bytes = $body->read(8192)) !== null) {
                            yield $bytes;
                        }
                    } finally {
                        $body->close();

                        throw new \RuntimeException('Request body cleanup failed.');
                    }
                })();
                $chunks->rewind();

                return new Chunks($chunks);
            }
        };
        $error = thrown(static fn() => $connection->run(
            context: serverContext(),
            handler: static fn() => new Response(Status::NO_CONTENT),
            decoders: new Codings([$decoder]),
        ));

        Assert::instanceOf($error, \RuntimeException::class);
        Assert::same($error->getMessage(), 'Request body cleanup failed.');
        Assert::same($outcomes, [[Status::NO_CONTENT, true]]);
        Assert::instanceOf($request, Request::class);
    }

    public function formatsThe500AndPropagatesTheHandlerError(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        Expect::exception(\RuntimeException::class)->withMessage('Private details');

        try {
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $context = new Context(new TextErrorHandler(), new Dispatcher());
            $connection->run($context, static fn() => throw new \RuntimeException('Private details'));
        } finally {
            Assert::same(
                actual: withoutResponseDate($output->bytes),
                expected: "HTTP/1.1 500 Internal Server Error\r\nContent-Length: 7\r\nConnection: close\r\n\r\nGET 500",
            );
        }
    }

    public function sendsAnHtml500AndPropagatesTheHandlerError(): void
    {
        $output = new RecordingWriter();
        $input = new StringReader("GET / HTTP/1.1\r\nHost: local\r\n\r\n");
        Expect::exception(\RuntimeException::class)->withMessage('Private details');

        try {
            $connection = new Connection($input, $output, new Config('/test.sock'));
            $connection->run(serverContext(), static fn() => throw new \RuntimeException('Private details'));
        } finally {
            Assert::same(
                actual: withoutResponseDate($output->bytes),
                expected: self::defaultErrorResponse(),
            );
        }
    }

    private static function defaultErrorResponse(): string
    {
        $body = <<<'HTML'
            <!doctype html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <title>500 Internal Server Error</title>
            </head>
            <body>
                <h1>500 Internal Server Error</h1>
            </body>
            </html>
            HTML;

        return "HTTP/1.1 500 Internal Server Error\r\nContent-Type: text/html; charset=utf-8\r\n"
            . 'Content-Length: ' . \strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
    }
}
