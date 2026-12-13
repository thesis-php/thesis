<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;
use Thesis\Dispatcher;
use Thesis\Http\ContentCoding\Gzip;
use Thesis\Http\Method;
use Thesis\Http\Server\ErrorHandler\HtmlErrorHandler;
use Thesis\Http\Server\Internal\Http1\RequestHead;
use Thesis\Http\Server\Internal\Http1\ResponseHead;
use Thesis\Http\Server\Middleware\EncodeResponse;
use Thesis\Http\Server\Middleware\Pipeline;
use Thesis\Http\Server\StaticFiles\Internal\FilePreconditions;
use Thesis\Http\Status;
use function Thesis\exceptionally;
use function Thesis\Http\Internal\collectBody;

#[Test]
final class StaticFilesTest
{
    #[DataSet([''])]
    #[DataSet(['..'])]
    #[DataSet(['sub/index.html'])]
    public static function requiresIndexNamesToBeSingleFilenames(string $index): void
    {
        Expect::exception(\ValueError::class)->withMessage('An index must be a filename.');
        new StaticFiles(__DIR__, indexes: ['index.html', $index]);
    }

    public static function requiresADirectoryForTheDocumentRoot(): void
    {
        $file = __FILE__;
        Expect::exception(\ValueError::class)->withMessage("Invalid document root '{$file}'.");
        new StaticFiles($file);
    }

    public static function interpretsAllThreeHttpDateFormatsAtTheFileTimestamp(): void
    {
        $modified = 784_111_777;
        $now = new \DateTimeImmutable('2026-12-12 12:00:00 GMT')->getTimestamp();

        foreach ([
            'Sun, 06 Nov 1994 08:49:37 GMT',
            'Sunday, 06-Nov-94 08:49:37 GMT',
            'Sun Nov  6 08:49:37 1994',
        ] as $date) {
            $request = new Request('GET', '/', ['If-Modified-Since' => $date]);
            Assert::same(FilePreconditions::evaluate($request, '"v1"', $modified, $now), Status::NOT_MODIFIED);
            Assert::null(FilePreconditions::evaluate($request, '"v1"', $modified + 1, $now));
        }

        $invalid = new Request('GET', '/', ['If-Modified-Since' => '?Sunday, 06-Nov-94 08:49:37 GMT']);
        Assert::null(FilePreconditions::evaluate($invalid, '"v1"', $modified, $now));
    }

    public static function revalidatesFilesAndStreamsOneRange(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'static-');
        \assert($path !== false);
        $files = new StaticFiles(\dirname($path), cacheBytes: 0);
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());
        $uri = '/' . basename($path);

        try {
            $empty = $files(new Request(Method::GET, $uri, ['Range' => 'bytes=-3']), $context);
            Assert::same($empty->status, Status::OK);
            Assert::same(collectBody($empty->takeBody()), '');

            file_put_contents($path, 'abcdef');
            touch($path, 784111777);
            $head = $files(new Request(Method::HEAD, $uri, ['Range' => 'bytes=1-2']), $context);
            Assert::same($head->status, Status::OK);
            $etag = $head->headers->get('etag');
            $date = $head->headers->get('last-modified');
            \assert($etag !== null && $date !== null);

            foreach ([Method::GET, Method::HEAD] as $method) {
                foreach ([
                    ['If-None-Match' => '*'],
                    ['If-None-Match' => '"a,b", W/' . $etag, 'Range' => 'bytes=80-'],
                    ['If-Modified-Since' => $date],
                    ['If-Modified-Since' => 'Sun Nov 06 08:49:37 1994'],
                    ['If-Modified-Since' => 'Sat, 31 Dec 2016 23:59:60 GMT'],
                ] as $headers) {
                    $response = $files(new Request($method, $uri, $headers), $context);
                    Assert::same($response->status, Status::NOT_MODIFIED);
                    Assert::same($response->headers->get('etag'), $etag);
                    Assert::same(collectBody($response->takeBody()), '');
                }
            }

            foreach ([
                ['If-None-Match' => '"other"', 'If-Modified-Since' => $date],
                ['Range' => 'bytes=1-2', 'If-Range' => 'W/' . $etag],
                ['Range' => 'bytes=1-2', 'If-Range' => '"old"'],
                ['Range' => 'unknown=1-2'],
                ['If-Modified-Since' => 'tomorrow'],
            ] as $headers) {
                $response = $files(new Request(Method::GET, $uri, $headers), $context);
                Assert::same($response->status, Status::OK);
                Assert::same(collectBody($response->takeBody()), 'abcdef');
            }

            $gzip = new EncodeResponse([new Gzip()]);
            $headers = ['Accept-Encoding' => 'gzip', 'If-None-Match' => 'W/' . $etag];
            $request = new Request(Method::GET, $uri, $headers);
            $cached = Pipeline::wrap($files, [$gzip])($request, $context);
            Assert::same($cached->status, Status::NOT_MODIFIED);
            Assert::same($cached->headers->get('etag'), 'W/' . $etag);
            Assert::same($cached->headers->get('content-encoding'), 'gzip');
            Assert::same(collectBody($cached->takeBody()), '');

            foreach (['3-4' => 'de', '3-' => 'def', '-3' => 'def', '3-999' => 'def'] as $range => $expected) {
                $headers = ['Range' => 'bytes=' . $range, 'If-Range' => $etag, 'Accept-Encoding' => 'gzip'];
                $request = new Request(Method::GET, $uri, $headers);
                $part = Pipeline::wrap($files, [$gzip])($request, $context);
                Assert::same($part->status, Status::PARTIAL_CONTENT);
                Assert::null($part->headers->get('content-encoding'));
                Assert::same($part->headers->get('content-range'), $range === '3-4' ? 'bytes 3-4/6' : 'bytes 3-5/6');
                $body = $part->takeBody();
                $head = ResponseHead::of($part, RequestHead::parse("GET / HTTP/1.1\r\nHost: localhost"), $body);
                Assert::string($head->toString(0))->contains('Content-Length: ' . \strlen($expected));
                Assert::false($body->isBuffered);
                Assert::same($body->read(1), 'd');
                Assert::same($body->read(8), substr($expected, 1));
                Assert::null($body->read(8));
            }

            $miss = $files(new Request(Method::GET, $uri, ['Range' => 'bytes=6-']), $context);
            Assert::same($miss->status, Status::RANGE_NOT_SATISFIABLE);
            Assert::same($miss->headers->get('content-range'), 'bytes */6');
        } finally {
            unlink($path);
        }
    }

    public static function interpretsTwoDigitYearsOnBothSidesOfTheFiftyYearLimit(): void
    {
        $now = new \DateTimeImmutable('2026-12-12 12:00:00 GMT');
        $limit = $now->modify('+50 years');

        foreach ([$limit->modify('-1 second'), $limit, $limit->modify('+1 second')->modify('-100 years')] as $date) {
            $request = new Request('GET', '/', ['If-Modified-Since' => $date->format('l, d-M-y H:i:s \G\M\T')]);
            $modified = $date->getTimestamp();
            Assert::same(
                actual: FilePreconditions::evaluate($request, '"v"', $modified, $now->getTimestamp()),
                expected: Status::NOT_MODIFIED,
            );
            Assert::null(FilePreconditions::evaluate($request, '"v"', $modified + 1, $now->getTimestamp()));
        }
    }

    public static function comparesFileTimesOnEitherSideOfALeapSecond(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'leap-');
        \assert($path !== false);
        $files = new StaticFiles(\dirname($path));
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());
        $uri = '/' . basename($path);
        $date = 'Sat, 31 Dec 2016 23:59:60 GMT';

        try {
            foreach ([
                [1_483_228_799, Status::NOT_MODIFIED, Status::OK],
                [1_483_228_800, Status::OK, Status::PRECONDITION_FAILED],
            ] as [$modified, $ifModified, $ifUnmodified]) {
                touch($path, $modified);

                $conditions = ['If-Modified-Since' => $ifModified, 'If-Unmodified-Since' => $ifUnmodified];

                foreach ($conditions as $field => $status) {
                    $request = new Request(Method::GET, $uri, [$field => $date]);
                    Assert::same($files($request, $context)->status, $status);
                }
            }
        } finally {
            unlink($path);
        }
    }

    public static function negotiatesRangeEncodingBeforeFilePreconditions(): void
    {
        $files = new StaticFiles(__DIR__);
        $gzip = new EncodeResponse([new Gzip()]);
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());
        $uri = '/' . basename(__FILE__);
        $headers = ['Range' => 'bytes=0-0', 'Accept-Encoding' => 'gzip, identity;q=0'];

        foreach ([[], ['If-Match' => '"stale"'], ['If-None-Match' => '*']] as $conditions) {
            $request = new Request(Method::GET, $uri, $headers + $conditions);
            $response = Pipeline::wrap($files, [$gzip])($request, $context);
            Assert::same($response->status, Status::NOT_ACCEPTABLE);
            Assert::same(collectBody($response->takeBody()), '');
        }
    }

    public static function servesIndexesAndAliasesThroughTheRouter(): void
    {
        $directory = sys_get_temp_dir() . '/static-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());

        try {
            file_put_contents($directory . '/home.CSS', 'first');
            symlink(__FILE__, $directory . '/outside');
            $files = new StaticFiles(
                directory: $directory,
                indexes: ['outside', 'home.CSS'],
                mimeTypes: ['css' => 'text/css; charset=utf-8'],
            );
            $mount = $files->mount('/docs/');
            $router = new Router([$mount, $files->mountFile('/home', 'home.CSS')]);

            $withoutMatch = ($mount->handler)(new Request(Method::GET, '/docs/'), $context);
            Assert::same(collectBody($withoutMatch->takeBody()), 'first');

            foreach (['/docs', '/docs/', '/docs/home.CSS', '/home'] as $uri) {
                $response = $router(new Request(Method::GET, $uri), $context);
                Assert::same($response->headers->get('content-type'), 'text/css; charset=utf-8');
                $body = $response->takeBody();
                Assert::true($body->isBuffered);
                Assert::same(collectBody($body), 'first');
                $options = $router(new Request(Method::OPTIONS, $uri), $context);
                Assert::same($options->status, Status::NO_CONTENT);
                Assert::same($options->headers->get('allow'), 'GET, HEAD, OPTIONS');
            }

            $missing = $router(new Request(Method::GET, '/docs/no-file'), $context);
            Assert::same($missing->status, Status::NOT_FOUND);

            $previous = $router(new Request(Method::HEAD, '/home'), $context)->headers->get('etag');
            $date = filemtime($directory . '/home.CSS');
            \assert($date !== false);
            file_put_contents($directory . '/home.CSS', 'other');
            touch($directory . '/home.CSS', $date);
            $changed = $router(new Request(Method::GET, '/home'), $context);
            Assert::same(collectBody($changed->takeBody()), 'other');
            Assert::notSame($changed->headers->get('etag'), $previous);
        } finally {
            @unlink($directory . '/outside');
            @unlink($directory . '/home.CSS');
            rmdir($directory);
        }
    }

    public static function servesFilesFromTheFilesystemRoot(): void
    {
        $size = exceptionally(static fn() => filesize(__FILE__));
        $path = implode('/', array_map(rawurlencode(...), explode('/', __FILE__)));
        $files = new StaticFiles('/');
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());

        $response = $files(new Request(Method::HEAD, $path), $context);

        Assert::same($response->status, Status::OK);
        Assert::same($response->headers->get('Content-Length'), (string) $size);
    }

    public static function checksStrongConditionsBeforeCacheAndRangeConditions(): void
    {
        $files = new StaticFiles(__DIR__);
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());
        $uri = '/' . basename(__FILE__);
        $head = $files(new Request(Method::HEAD, $uri), $context);
        $etag = $head->headers->get('etag');
        \assert($etag !== null);
        $past = 'Sun, 06 Nov 1994 08:49:37 GMT';

        foreach ([
            [['If-Match' => 'W/' . $etag, 'If-None-Match' => '*'], Status::PRECONDITION_FAILED],
            [['If-Unmodified-Since' => $past, 'Range' => 'bytes=0-0'], Status::PRECONDITION_FAILED],
            [['If-Match' => '"other", ' . $etag, 'If-Unmodified-Since' => $past], Status::OK],
            [['If-Match' => '*', 'If-None-Match' => $etag], Status::NOT_MODIFIED],
        ] as [$headers, $status]) {
            Assert::same($files(new Request(Method::GET, $uri, $headers), $context)->status, $status);
        }

        $headers = ['Range' => 'bytes=0-0', 'If-Match' => $etag, 'If-None-Match' => '*', 'Accept-Encoding' => 'gzip'];
        $request = new Request(Method::GET, $uri, $headers);
        $middleware = new EncodeResponse([new Gzip()]);
        $cached = Pipeline::wrap($files, [$middleware])($request, $context);
        Assert::same($cached->status, Status::NOT_MODIFIED);
        Assert::same($cached->headers->get('etag'), $etag);

        $headers = ['If-Match' => $etag, 'Accept-Encoding' => 'gzip, identity;q=0'];
        $request = new Request(Method::GET, $uri, $headers);
        $middleware = new EncodeResponse([new Gzip()]);
        $encoded = Pipeline::wrap($files, [$middleware])($request, $context);
        Assert::same($encoded->status, Status::PRECONDITION_FAILED);
        Assert::same($encoded->headers->get('content-encoding'), 'gzip');
        Assert::string((string) gzdecode(collectBody($encoded->takeBody())))->contains('412');
    }

    public static function streamsMultipartFromOneVersionAndCoalescesRanges(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ranges');
        \assert($path !== false);
        $files = new StaticFiles(\dirname($path), mimeTypes: ['' => 'text/plain; charset=utf-8'], cacheBytes: 0);
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());
        $uri = '/' . basename($path);

        try {
            file_put_contents($path, '0123456789');
            $headers = ['Range' => 'bytes=1-2,,2-3,7-8,20-', 'Accept-Encoding' => 'gzip'];
            $request = new Request(Method::GET, $uri, $headers);
            $middleware = new EncodeResponse([new Gzip()]);
            $response = Pipeline::wrap($files, [$middleware])($request, $context);
            Assert::same($response->status, Status::PARTIAL_CONTENT);
            Assert::null($response->headers->get('content-encoding'));
            Assert::null($response->headers->get('content-range'));
            $type = $response->headers->get('content-type') ?? '';
            Assert::string($type)->matchesRegex('~\Amultipart/byteranges; boundary=[0-9a-f]{36}\z~');
            $boundary = substr($type, \strlen('multipart/byteranges; boundary='));

            file_put_contents($path . '.next', 'abcdefghij');
            rename($path . '.next', $path);
            $body = $response->takeBody();
            $head = ResponseHead::of($response, RequestHead::parse('GET / HTTP/1.0'), $body);
            Assert::same($head->status, Status::PARTIAL_CONTENT);
            Assert::same(
                actual: collectBody($body),
                expected: "--{$boundary}\r\n"
                    . "Content-Type: text/plain; charset=utf-8\r\nContent-Range: bytes 1-3/10\r\n\r\n123\r\n"
                    . "--{$boundary}\r\n"
                    . "Content-Type: text/plain; charset=utf-8\r\nContent-Range: bytes 7-8/10\r\n\r\n78\r\n"
                    . "--{$boundary}--\r\n",
            );

            $single = $files(new Request(Method::GET, $uri, ['Range' => 'bytes=0-1,2-3']), $context);
            Assert::same($single->headers->get('content-range'), 'bytes 0-3/10');
            Assert::same(collectBody($single->takeBody()), 'abcd');
            $headers = ['Range' => 'bytes=0-1', 'Accept-Encoding' => 'gzip, identity;q=0'];
            $request = new Request(Method::GET, $uri, $headers);
            $middleware = new EncodeResponse([new Gzip()]);
            $refused = Pipeline::wrap($files, [$middleware])($request, $context);
            Assert::same($refused->status, Status::NOT_ACCEPTABLE);
            $tooMany = 'bytes=' . implode(',', array_fill(0, 17, '0-0'));
            $request = new Request(Method::GET, $uri, ['Range' => $tooMany]);
            Assert::same($files($request, $context)->status, Status::OK);
        } finally {
            @unlink($path . '.next');
            unlink($path);
        }
    }

    public static function resumesLargeFilesAcrossHandlersInOneRelease(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'release-');
        \assert($path !== false);
        $uri = '/' . basename($path);
        $directory = \dirname($path);
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());

        try {
            file_put_contents($path, str_repeat('0123456789', 8192));
            $worker = new StaticFiles($directory, assetBuildId: 'first');
            $tag = $worker(new Request(Method::HEAD, $uri), $context)->headers->get('etag');
            \assert($tag !== null);
            $headers = ['Range' => 'bytes=-3', 'If-Range' => $tag];
            $request = new Request(Method::GET, $uri, $headers);
            $other = new StaticFiles($directory, assetBuildId: 'first');
            $partial = $other($request, $context);
            Assert::same($partial->status, Status::PARTIAL_CONTENT);
            Assert::same(collectBody($partial->takeBody()), '789');

            file_put_contents($path . '.next', str_repeat('abcdefghij', 8192));
            rename($path . '.next', $path);
            $updated = $worker($request, $context);
            Assert::same($updated->status, Status::OK);
            Assert::notSame($updated->headers->get('etag'), $tag);
            Assert::same($updated->takeBody()->read(3), 'abc');
        } finally {
            @unlink($path . '.next');
            unlink($path);
        }
    }

    public static function followsAReplacedRootDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/document-root-' . bin2hex(random_bytes(8));
        mkdir($directory);
        mkdir($directory . '/first');
        mkdir($directory . '/second');
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());

        try {
            file_put_contents($directory . '/first/message', 'old');
            file_put_contents($directory . '/second/message', 'new release');
            symlink('first', $directory . '/current');
            $root = new StaticFiles($directory . '/current');
            $get = new Request(Method::GET, '/message');
            Assert::same(collectBody($root($get, $context)->takeBody()), 'old');

            symlink('second', $directory . '/next');
            $replace = exceptionally(static fn() => proc_open(
                command: [
                    PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);',
                    $directory . '/next', $directory . '/current',
                ],
                descriptor_spec: [],
                pipes: $pipes,
            ));
            Assert::same(proc_close($replace), 0);
            $head = $root(new Request(Method::HEAD, '/message'), $context);
            Assert::same($head->headers->get('Content-Length'), '11');
            Assert::same(collectBody($root($get, $context)->takeBody()), 'new release');
        } finally {
            @unlink($directory . '/next');
            @unlink($directory . '/current');
            @unlink($directory . '/first/message');
            @unlink($directory . '/second/message');
            rmdir($directory . '/first');
            rmdir($directory . '/second');
            rmdir($directory);
        }
    }

    public static function servesCurrentFilesUnderTheMountedDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/document-root-' . bin2hex(random_bytes(8));
        mkdir($directory);
        mkdir($directory . '/public');
        $context = new Context(new HtmlErrorHandler(), new Dispatcher());

        $types = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            'json' => 'application/json',
            'unknown' => 'application/octet-stream',
        ];

        try {
            $root = new StaticFiles($directory, cacheBytes: 0);

            foreach ($types as $extension => $type) {
                $name = "public/example.{$extension}";
                file_put_contents($directory . '/' . $name, 'first');
                $uri = '/public/%65xample.' . $extension . '?version=1';
                $get = $root(new Request(Method::GET, $uri), $context);
                Assert::same($get->headers->get('Content-Type'), $type);
                $body = $get->takeBody();
                Assert::false($body->isBuffered);
                Assert::same($body->size, 5);
                Assert::same($body->read(2), 'fi');

                file_put_contents($directory . '/replacement', 'second');
                rename($directory . '/replacement', $directory . '/' . $name);
                Assert::same($body->read(8), 'rst');
                Assert::null($body->read(8));
                $body->close();
                $head = $root(new Request(Method::HEAD, $uri), $context);
                Assert::same($head->headers->get('Content-Length'), '6');
                Assert::same($head->headers->get('Content-Type'), $type);
                Assert::same(collectBody($head->takeBody()), '');
                Assert::same(collectBody($root(new Request(Method::GET, $uri), $context)->takeBody()), 'second');
                unlink($directory . '/' . $name);
            }

            $router = new Router([$root->mount('/static')]);
            symlink(__FILE__, $directory . '/outside');
            file_put_contents($directory . '/replacement', 'mounted');
            $get = $router(new Request(Method::GET, '/static/replacement'), $context);
            Assert::same(collectBody($get->takeBody()), 'mounted');
            $head = $router(new Request(Method::HEAD, '/static/%72eplacement'), $context);
            Assert::same($head->headers->get('Content-Length'), '7');
            $miss = $router(new Request(Method::GET, '/replacement'), $context);
            Assert::same($miss->status, Status::NOT_FOUND);

            $post = $root(new Request(Method::POST, '/static/file'), $context);
            Assert::same($post->status, Status::METHOD_NOT_ALLOWED);
            Assert::same($post->headers->get('Allow'), 'GET, HEAD, OPTIONS');

            foreach (['outside', 'public', 'missing'] as $path) {
                Assert::same($root(new Request(Method::GET, '/' . $path), $context)->status, Status::NOT_FOUND);
            }
        } finally {
            @unlink($directory . '/outside');

            foreach (array_keys($types) as $extension) {
                @unlink($directory . '/public/example.' . $extension);
            }
            @unlink($directory . '/replacement');
            rmdir($directory . '/public');
            rmdir($directory);
        }
    }
}
