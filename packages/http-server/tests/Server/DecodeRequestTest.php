<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Test;
use Thesis\Http\ContentCoding\Deflate;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\Server\Internal\Connection;
use Thesis\Http\Server\Stub\RecordingWriter;
use Thesis\Io\StringReader;
use function Thesis\Http\serverContext;

#[Test]
final class DecodeRequestTest
{
    public function decodesInReverseOrderAndKeepsTheReceivedHeaders(): void
    {
        $member = gzencode('abc');
        \assert($member !== false);
        $encoded = gzcompress($member . $member);
        \assert($encoded !== false);
        $length = (string) \strlen($encoded);
        $output = self::exchange($encoded, 'X-GZip, deflate', static function (Request $request) use ($length) {
            Assert::same($request->headers->get('content-encoding'), 'X-GZip, deflate');
            Assert::same($request->headers->get('content-length'), $length);
            Assert::same(implode('', iterator_to_array($request->body->getIterator(2))), 'abcabc');

            return new Response(204);
        });
        Assert::string($output)->startsWith('HTTP/1.1 204 ');
    }

    public function enforcesTheDecodedLimitAndValidatesCorruptStreamsWhenRead(): void
    {
        $read = static function (Request $request) {
            $request->body->readJson();

            return new Response(204);
        };

        foreach ([64 => 204, 65 => 413] as $length => $status) {
            $bytes = gzencode(str_pad('[1]', $length));
            \assert($bytes !== false);
            $response = self::exchange($bytes, 'gzip', $read, new Config('/test.sock', maxBodyBytes: 64));
            Assert::string($response)->startsWith("HTTP/1.1 {$status} ");
            Assert::string(self::exchange(substr($bytes, 0, -1), 'gzip', $read))->startsWith('HTTP/1.1 400 ');
        }

        Assert::string(self::exchange('bad', 'gzip', static fn() => new Response(204)))->startsWith('HTTP/1.1 204 ');
    }

    public function rejectsInvalidDeflateStreams(): void
    {
        $encoded = gzcompress('abc');
        $raw = gzdeflate('abc');
        \assert($encoded !== false && $raw !== false);
        $read = static function (Request $request) {
            iterator_count($request->body);

            return new Response(204);
        };

        foreach ([$raw, substr($encoded, 0, -1), $encoded . $encoded, $encoded . 'x'] as $invalid) {
            Assert::string(self::exchange($invalid, 'deflate', $read))->startsWith('HTTP/1.1 400 ');
        }

        Assert::string(self::exchange($encoded, 'deflate', $read))->startsWith('HTTP/1.1 204 ');
        Assert::string(self::exchange('abc', ', IDENTITY,', $read))->startsWith('HTTP/1.1 204 ');
    }

    public function rejectsUnknownCodingsBeforeDispatch(): void
    {
        $output = self::exchange('', 'gzip, br', static fn() => throw new \LogicException());
        Assert::string($output)->startsWith('HTTP/1.1 415 ');
        Assert::string(strtolower($output))->contains('accept-encoding: gzip, deflate');
    }

    /**
     * @param callable(Request, Context): Response $handler
     */
    private static function exchange(
        string $bytes,
        string $coding,
        callable $handler,
        Config $config = new Config('/test.sock'),
    ): string {
        $length = \strlen($bytes);
        $wire = "POST / HTTP/1.1\r\nHost: local\r\nContent-Encoding: {$coding}\r\n"
            . "Content-Length: {$length}\r\nConnection: close\r\n\r\n{$bytes}";
        $output = new RecordingWriter();
        $connection = new Connection(
            input: new StringReader($wire),
            output: $output,
            config: $config,
        );
        $connection->run(serverContext(), $handler, decoders: new Codings([new Gzip(), new Deflate()]));

        return $output->bytes;
    }
}
