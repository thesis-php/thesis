<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\Body\Chunks;
use Thesis\Http\BodyReader;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\ContentDecoder;
use Thesis\Http\Server\Internal\Connection;
use Thesis\Http\Server\Stub\ContinueReader;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Http\Server\Stub\TextErrorHandler;
use Thesis\Http\Status;
use Thesis\Io\ReadFailed;
use Thesis\Io\StringReader;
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
        $connection->run(
            context: serverContext(),
            handler: static fn(Request $request) => new Response(body: $request->uri->getRawPath()),
        );

        Assert::same(
            actual: withoutResponseDate($output->bytes),
            expected: "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\n/"
                . "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\n/next",
        );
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

    public function reportsACompletedErrorWriteWhenBodyCleanupFails(): void
    {
        $outcomes = [];
        $onEnd = static function (Event\RequestEnded $event) use (&$outcomes) {
            $outcomes[] = $event->responseWritten;
        };
        $output = new RecordingWriter();
        $connection = new Connection(
            input: new StringReader("HEAD / HTTP/1.1\r\nHost: local\r\n\r\n"),
            output: $output,
            config: new Config('/test.sock'),
            requestEnded: new Dispatcher([$onEnd]),
        );
        $errorHandler = new class implements ErrorHandler {
            public function handleError(int $status, Request $request): Response
            {
                $body = new Chunks(static function () {
                    try {
                        yield 'body';
                    } finally {
                        throw new \RuntimeException('Cleanup failed.');
                    }
                });
                $body->read(1);

                return new Response($status, body: $body);
            }
        };
        $context = new Context($errorHandler, new Dispatcher());
        $error = new \RuntimeException('Handler failed.');
        Assert::same(thrown(static fn() => $connection->run($context, static fn() => throw $error)), $error);

        Assert::string($output->bytes)->startsWith('HTTP/1.1 500 ');
        Assert::same($outcomes, [true]);
    }

    public function reportsACompletedWriteWhenRequestBodyCleanupFails(): void
    {
        $outcomes = [];
        $onEnd = static function (Event\RequestEnded $event) use (&$outcomes) {
            $outcomes[] = [$event->status, $event->responseWritten];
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
