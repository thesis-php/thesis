<?php

declare(strict_types=1);

namespace Thesis\Http\Benchmarks;

use Tally\Attribute\DataProvider;
use Tally\Attribute\Linear;
use Tally\Attribute\Warmup;
use Thesis\Http\Headers;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Internal\Connection;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Io\StringReader;
use function Thesis\Async\async;
use function Thesis\Http\serverContext;

#[Warmup(1)]
final class ServerConnectionBench
{
    /**
     * @return iterable<string, array{positive-int}>
     */
    public static function sizes(): iterable
    {
        foreach ([32, 128, 512] as $count) {
            yield "requests-{$count}" => [$count];
        }
    }

    /**
     * @param positive-int $count
     */
    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchPlaintext(int $count): void
    {
        $input = new StringReader(str_repeat("GET /plaintext HTTP/1.1\r\nHost: localhost\r\n\r\n", $count));
        $output = new RecordingWriter();

        async(static function () use ($input, $output, $count) {
            $connection = new Connection($input, $output, new Config('/test.sock', maxRequestsPerConnection: $count));
            $connection->run(serverContext(), static fn() => new Response(
                headers: new Headers(['Content-Type' => 'text/plain']),
                body: 'Hello, World!',
            ));
        });

        if (substr_count($output->bytes, 'Hello, World!') !== $count) {
            throw new \LogicException('The server did not finish every response.');
        }
    }

    /**
     * @param positive-int $count
     */
    #[DataProvider('sizes')]
    #[Linear('count')]
    public function benchChunkedPost(int $count): void
    {
        $wire = "POST / HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n2\r\n20\r\n0\r\n\r\n";
        $input = new StringReader(str_repeat($wire, $count));
        $output = new RecordingWriter();

        async(static function () use ($input, $output, $count) {
            $connection = new Connection($input, $output, new Config('/test.sock', maxRequestsPerConnection: $count));
            $connection->run(
                context: serverContext(),
                handler: static fn(Request $request) => new Response(body: $request->body->readBytes()),
            );
        });

        if (substr_count($output->bytes, "\r\n\r\n20") !== $count) {
            throw new \LogicException('The server did not return every chunked payload.');
        }
    }
}
