<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Thesis\Http\BodyReader\Chunks;
use Thesis\Http\BodyReader\Internal\OpenedFile;
use Thesis\Http\Method;
use Thesis\Http\Server\Router\Route;
use Thesis\Http\Server\StaticFiles\Internal\FilePreconditions;
use Thesis\Http\Server\StaticFiles\Internal\FileRanges;
use Thesis\Http\Server\StaticFiles\Internal\MultipartFile;
use Thesis\Http\Server\StaticFiles\Internal\StaticFileCache;
use Thesis\Http\Status;
use Thesis\Io\ReadFailed;
use function Thesis\Http\Server\Internal\decodeRequestPath;
use const Thesis\Http\Server\Router\ROUTE_MATCH;

/**
 * Streams files from a directory in response to GET and HEAD requests.
 *
 * @api
 */
final readonly class StaticFiles
{
    private string $directory;

    private ExtensionMimeTypeDetector $types;

    private StaticFileCache $cache;

    /**
     * @param list<string> $indexes index filenames in lookup order
     * @param array<string, string> $mimeTypes media types keyed by lowercase extension
     * @param non-negative-int $cacheBytes
     * @param ?string $assetBuildId ID of an immutable asset build (e.g. a Git SHA). Workers on the same filesystem use
     *        this ID to keep large-file ETags stable across restarts. Null uses a random tag per cache entry.
     * @throws \ValueError for an invalid root or index filename
     * @throws \RuntimeException if the working directory cannot be determined for a relative root
     */
    public function __construct(
        string $directory,
        private array $indexes = ['index.html', 'index.htm'],
        private array $mimeTypes = [],
        int $cacheBytes = 4 * 1024 * 1024,
        ?string $assetBuildId = null,
    ) {
        foreach ($indexes as $index) {
            if (\in_array($index, ['', '.', '..'], strict: true) || strpbrk($index, "/\0") !== false) {
                throw new \ValueError('An index must be a filename.');
            }
        }

        $this->cache = new StaticFileCache($cacheBytes, $assetBuildId);

        if ($directory === '' || !is_dir($directory)) {
            throw new \ValueError("Invalid document root '{$directory}'.");
        }

        if (!str_starts_with($directory, '/')) {
            $cwd = getcwd();

            if ($cwd === false) {
                throw new \RuntimeException("Cannot resolve relative document root '{$directory}'.");
            }
            $directory = $cwd . '/' . $directory;
        }
        $this->directory = $directory;
        $this->types = new ExtensionMimeTypeDetector();
    }

    /**
     * Serves the directory below a URL prefix through the router.
     */
    public function mount(string $prefix): Route
    {
        return new Route(
            methods: [Method::GET, Method::HEAD, Method::OPTIONS],
            pattern: rtrim($prefix, '/') . '/{path*}',
            handler: fn(Request $request, Context $context) => $this->serve(
                name: $context->get(ROUTE_MATCH)?->param('path') ?? '',
                request: $request,
                context: $context,
            ),
        );
    }

    public function mountFile(string $pattern, string $filename): Route
    {
        return new Route(
            methods: [Method::GET, Method::HEAD, Method::OPTIONS],
            pattern: $pattern,
            handler: fn(Request $request, Context $context) => $this->serve($filename, $request, $context),
        );
    }

    public function __invoke(Request $request, Context $context): Response
    {
        if (!\in_array($request->method, [Method::GET, Method::HEAD, Method::OPTIONS], strict: true)) {
            $response = $context->errorHandler->handleError(Status::METHOD_NOT_ALLOWED, $request);

            return $response->withHeader('Allow', 'GET, HEAD, OPTIONS');
        }

        $path = decodeRequestPath($request->uri->getRawPath());

        if ($path === null) {
            return $context->errorHandler->handleError(Status::BAD_REQUEST, $request);
        }

        if (!str_starts_with($path, '/')) {
            return $context->errorHandler->handleError(Status::NOT_FOUND, $request);
        }

        // The filesystem resolves the same path if the root and name supply consecutive separators.
        // @infection-ignore DecrementInteger, UnwrapSubstr
        return $this->serve(substr($path, 1), $request, $context);
    }

    private function serve(string $name, Request $request, Context $context): Response
    {
        // Another process may have replaced a file or retargeted a symlink since the last request.
        clearstatcache(clear_realpath_cache: true);
        $root = realpath($this->directory);

        if ($root === false) {
            return $context->errorHandler->handleError(Status::NOT_FOUND, $request);
        }

        $prefix = rtrim($root, '/') . '/';
        $file = realpath($prefix . $name);

        if ($file === false || ($file !== $root && !str_starts_with($file, $prefix))) {
            return $context->errorHandler->handleError(Status::NOT_FOUND, $request);
        }

        if (is_dir($file)) {
            foreach ($this->indexes as $index) {
                $candidate = realpath($file . '/' . $index);

                if ($candidate !== false && str_starts_with($candidate, $prefix) && is_file($candidate)) {
                    $file = $candidate;
                    $name = $index;
                    // Once $file is a regular file, further lookups beneath it cannot find an index.
                    // @infection-ignore Break_
                    break;
                }
            }
        }

        try {
            $opened = OpenedFile::open($file);
        } catch (ReadFailed) {
            return $context->errorHandler->handleError(Status::NOT_FOUND, $request);
        }

        if ($request->method === Method::OPTIONS) {
            return new Response(
                status: Status::NO_CONTENT,
                headers: ['Allow' => 'GET, HEAD, OPTIONS', 'Accept-Ranges' => 'bytes'],
            );
        }

        $version = $this->cache->lookup($opened);
        $etag = $version->etag;
        $now = time();
        $modified = min($opened->modified, $now);
        $headers = [
            'Accept-Ranges' => 'bytes',
            'ETag' => $etag,
            'Last-Modified' => gmdate(FilePreconditions::DATE_FORMAT, $modified),
        ];

        $condition = FilePreconditions::evaluate($request, $etag, $modified, $now);

        if ($condition === Status::PRECONDITION_FAILED) {
            return $context->errorHandler->handleError($condition, $request)->withHeader('Accept-Ranges', 'bytes');
        }

        if ($condition === Status::NOT_MODIFIED) {
            return new Response(status: $condition, headers: $headers);
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = $this->mimeTypes[$extension]
            ?? $this->types->detectMimeTypeFromPath($name)
            ?? 'application/octet-stream';
        $headers['Content-Type'] = $type;
        $size = $opened->size;

        if ($request->method === Method::HEAD) {
            $headers['Content-Length'] = (string) $size;

            return new Response(headers: $headers);
        }

        $range = $request->headers->get('range');
        $validator = $request->headers->get('if-range');

        // File timestamps have second precision. Only the strong tag identifies an exact version.
        $ranges = $range !== null && ($validator === null || $validator === $etag)
            ? FileRanges::parse($range, $size)
            : null;

        if ($ranges === null) {
            return new Response(headers: $headers, body: $version->slice(0, $size));
        }

        if ($ranges === []) {
            return $context->errorHandler->handleError(Status::RANGE_NOT_SATISFIABLE, $request)
                ->withHeader('Content-Range', "bytes */{$size}")
            ;
        }

        if (\count($ranges) === 1) {
            [$first, $last] = $ranges[0];
            /** @var positive-int */
            $length = $last - $first + 1;
            $headers['Content-Range'] = "bytes {$first}-{$last}/{$size}";

            return new Response(
                status: Status::PARTIAL_CONTENT,
                headers: $headers,
                body: $version->slice($first, $length),
            );
        }

        $boundary = bin2hex(random_bytes(18));
        $headers['Content-Type'] = 'multipart/byteranges; boundary=' . $boundary;
        $chunks = new MultipartFile($version, $ranges, $boundary, $type);

        return new Response(
            status: Status::PARTIAL_CONTENT,
            headers: $headers,
            body: new Chunks($chunks),
        );
    }
}
