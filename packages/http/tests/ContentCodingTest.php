<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\ContentCoding\Deflate;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\ScriptedReader;
use Thesis\Http\Stub\NamedEncoder;
use Thesis\Io\Buffer;
use Thesis\Io\StreamClosed;
use function Thesis\Http\Internal\collectBody;

#[Test]
final class ContentCodingTest
{
    public function rejectsReservedAndInvalidCodingAliases(): void
    {
        foreach (['identity', '*', 'not a token', 'gzip'] as $alias) {
            $register = static fn() => new Codings([new Gzip(), new NamedEncoder(['custom', $alias])]);
            Assert::same(failure($register), "Invalid or duplicate content coding '{$alias}'.");
        }
    }

    public function looksUpCanonicalCodingNamesAndAliases(): void
    {
        $gzip = new Gzip();
        $deflate = new Deflate();
        $codings = new Codings([$gzip, $deflate]);
        Assert::same($codings->byName, ['gzip' => $gzip, 'deflate' => $deflate]);
        Assert::same($codings->canonical('X-GZIP'), 'gzip');
        Assert::same($codings->canonical('DEFLATE'), 'deflate');
        Assert::null($codings->canonical('unknown'));
        Expect::exception(\ValueError::class)->withMessage("Invalid or duplicate content coding 'gzip'.");
        new Codings([$gzip, $gzip]);
    }

    public function encodesBothWireFormatsAndUpdatesTrailers(): void
    {
        $payload = str_repeat("abc\0", 2100);
        $trailers = new Headers(['etag' => '"v1"', 'content-digest' => 'old', 'repr-digest' => 'old']);

        foreach ([new Gzip(), new Deflate()] as $coding) {
            $gzip = $coding instanceof Gzip;
            Assert::same($coding->names, $gzip ? ['gzip', 'x-gzip'] : ['deflate']);
            $reader = $coding->encode(new BodyReader\Bytes($payload, $trailers));
            Assert::true($reader->isBuffered);
            Assert::true($reader->mayHaveTrailers);
            Assert::null($reader->size);
            $encoded = '';

            while (($bytes = $reader->read(7)) !== null) {
                Assert::true(\strlen($bytes) <= 7);
                $encoded .= $bytes;
            }

            Assert::same($gzip ? gzdecode($encoded) : gzuncompress($encoded), $payload);
            Assert::same(lines($reader->trailers()), [['etag', 'W/"v1"']]);
            Assert::null($reader->read(1));
        }
    }

    public function readsAcrossGzipMembersAtTheDecodedByteLimit(): void
    {
        $first = gzencode('abc');
        $second = gzencode('def');
        \assert($first !== false && $second !== false);
        $reader = new Gzip()->decode(new Chunks([substr($first, 0, 8), substr($first, 8) . $second]), 6);
        Assert::null($reader->size);
        Assert::false($reader->isBuffered);
        Assert::false($reader->mayHaveTrailers);
        Assert::same($reader->read(2), 'ab');
        Assert::same($reader->read(2), 'c');
        Assert::same($reader->read(8), 'def');
        Assert::null($reader->read(8));
        Assert::null($reader->read(8));
    }

    public function waitsForEofBeforeReturningDecodedTrailers(): void
    {
        $compressed = gzcompress('abc');
        \assert($compressed !== false);
        $trailers = ['x-end' => 'yes', 'repr-digest' => 'old', 'content-digest' => 'old'];
        $source = new BodyReader\Bytes($compressed, $trailers);
        $reader = new Deflate()->decode($source, 3);
        Assert::true($reader->isBuffered);
        Assert::true($reader->mayHaveTrailers);
        Assert::same($reader->read(3), 'abc');
        Assert::null($reader->read(1));
        Assert::same(lines($reader->trailers()), [['x-end', 'yes']]);
    }

    public function decodedTrailersArePendingBeforeEof(): void
    {
        $reader = new Deflate()->decode(new BodyReader\Bytes('', ['x-end' => 'yes']), 0);
        Expect::exception(\LogicException::class)->withMessage('Decoded trailers are pending.');
        $reader->trailers();
    }

    #[DataProvider('invalidDeflateStreams')]
    public function rejectsInvalidDeflateStreams(string $compressed, string $message): void
    {
        $reader = new Deflate()->decode(new BodyReader\Bytes($compressed), 6);
        Expect::exception(DecodingFailed::class)->withMessage($message);
        collectBody($reader);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDeflateStreams(): iterable
    {
        $encoded = gzcompress('one');
        $raw = gzdeflate('one');
        \assert($encoded !== false && $raw !== false);
        yield 'raw deflate' => [$raw, 'Invalid compressed body.'];
        yield 'truncated' => [substr($encoded, 0, -1), 'Incomplete compressed body.'];
        yield 'second stream' => [$encoded . $encoded, 'Unexpected bytes after the deflate stream.'];
        yield 'trailing byte' => [$encoded . 'x', 'Unexpected bytes after the deflate stream.'];
    }

    public function enforcesTheLimitAcrossGzipMembers(): void
    {
        $compressed = gzencode('one');
        \assert($compressed !== false);
        $reader = new Gzip()->decode(new BodyReader\Bytes($compressed . $compressed), 5);
        Assert::same($reader->read(3), 'one');
        Expect::exception(DecodingFailed::class)->withMessage('The decoded body exceeds its byte limit.');
        $reader->read(3);
    }

    public function closingADecoderDiscardsBufferedOutput(): void
    {
        $compressed = gzencode('abc');
        \assert($compressed !== false);
        $reader = new Gzip()->decode(new BodyReader\Bytes($compressed), 3);
        Assert::same($reader->read(1), 'a');
        $reader->close();
        Expect::exception(StreamClosed::class);
        $reader->read(1);
    }

    public function encodesEveryChunkAndPreservesWeakEtags(): void
    {
        $first = str_repeat('a', 8192);
        $source = new Chunks(static function () use ($first) {
            yield $first;
            yield 'two';

            return new Headers(['etag' => 'W/"v1"']);
        });
        $reader = new Gzip()->encode($source);
        Assert::same(gzdecode(collectBody($reader)), $first . 'two');
        Assert::same($reader->trailers()->get('etag'), 'W/"v1"');
    }

    public function closingAnEncoderDiscardsPendingBytesAndClosesItsSource(): void
    {
        $source = new Chunks(['abc', 'def']);
        $reader = new Gzip()->encode($source);
        Assert::notNull($reader->read(1));
        $reader->close();
        Expect::exception(StreamClosed::class);
        $source->read(1);
    }

    public function readingAClosedEncoderFailsEvenWithOutputPending(): void
    {
        $reader = new Gzip()->encode(new BodyReader\Bytes('a'));
        $reader->read(1);
        $reader->close();
        Expect::exception(StreamClosed::class);
        $reader->read(1);
    }

    public function limitsEachCompressedInputRead(): void
    {
        $bytes = gzencode('a');
        \assert($bytes !== false);
        $bytes = str_repeat($bytes, 100);
        $source = new ScriptedReader($bytes);
        $reader = new Gzip()->decode(new FixedLengthReader(new Buffer(), $source, size: \strlen($bytes)), 100);
        Assert::same($reader->read(1), 'a');
        Assert::same($source->requests, [1024]);
    }

    public function finishedDecoderDoesNotReadItsSourceAgain(): void
    {
        $bytes = gzencode('a');
        \assert($bytes !== false);
        $source = new Chunks([$bytes]);
        $reader = new Gzip()->decode($source, 1);
        Assert::same(collectBody($reader), 'a');
        $source->close();
        Assert::null($reader->read(1));
        $reader->close();
        Expect::exception(StreamClosed::class);
        $reader->read(1);
    }

    public function decodingFailureClosesTheSource(): void
    {
        $released = false;
        $source = new Chunks(static function () use (&$released) {
            try {
                yield 'invalid';
            } finally {
                $released = true;
            }
        });
        $reader = new Gzip()->decode($source, 3);
        Expect::exception(DecodingFailed::class);

        try {
            $reader->read(1);
        } finally {
            Assert::true($released);
        }
    }

    public function closingDuringTheFirstReadStopsCompression(): void
    {
        $source = new ScriptedReader('a');
        $source->beforeRead = static function () {
            \Fiber::suspend();
        };
        $body = new Gzip()->encode(new FixedLengthReader(new Buffer(), $source, size: 1));
        $reading = new \Fiber(static fn() => $body->read(1));
        $reading->start();

        $body->close();
        Expect::exception(StreamClosed::class);
        $reading->resume();
    }
}
