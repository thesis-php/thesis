<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Thesis\Async\Group;
use Thesis\Async\LocalKeyedSemaphore;
use Thesis\Async\Lock;
use Thesis\Http\BodyReader;
use Thesis\Http\Client\Config;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\Framing;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Method;
use Thesis\Io\Buffer;
use Thesis\Io\ReadFailed;
use Thesis\Net\ClientTls;
use Thesis\Net\Socket;
use function Thesis\Async\async;
use function Thesis\Http\Internal\Http1\encodeChunk;
use function Thesis\Http\Internal\Http1\encodeLastChunk;
use function Thesis\Net\connect;

/**
 * @internal
 */
final readonly class Http1Transport
{
    private const int UPLOAD_CHUNK_SIZE = 8192;

    /**
     * @var \Closure(non-empty-string, int<0, 65535>, ?ClientTls): Socket
     */
    private \Closure $connect;

    private ConnectionPool $pool;

    private LocalKeyedSemaphore $slots;

    /**
     * @param null|callable(non-empty-string, int<0, 65535>, ?ClientTls): Socket $connector
     */
    public function __construct(
        private Config $config,
        ?callable $connector,
    ) {
        $this->connect = $connector === null ? connect(...) : $connector(...);
        $this->slots = new LocalKeyedSemaphore($config->maxConnectionsPerOrigin);
        $this->pool = new ConnectionPool($config->maxIdleConnections);
    }

    /**
     * Returns after reading the final response head. Close the body to abandon the download.
     */
    public function send(Request $request): Response
    {
        $slot = null;
        $socket = null;
        $body = $request->takeBody();

        try {
            try {
                $scheme = $request->uri->getScheme();

                if (!\in_array($scheme, ['http', 'https'], strict: true) || $request->method === Method::CONNECT) {
                    throw new \ValueError('The client requires an HTTP or HTTPS request without tunneling.');
                }

                if ($request->uri->getRawUserInfo() !== null) {
                    throw new \ValueError('Supply credentials in request headers, not in the URI.');
                }

                $head = RequestHead::of($request, body: $body);
                /** @var non-empty-string RequestHead has checked the host. */
                $host = $request->uri->getHost();
                /** @var int<0, 65535> RequestHead has checked the port. */
                $port = $request->uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
                $origin = \sprintf('%s://%s:%d', $scheme, $host, $port);
                $slot = $this->slots->acquire($origin);

                $tls = $scheme === 'https' ? $this->config->tls : null;
                $socket = $this->pool->take($origin) ?? ($this->connect)($host, $port, $tls);
                $protocol = $socket->tls?->alpnProtocol;

                if ($protocol !== null && $protocol !== 'http/1.1') {
                    throw new ReadFailed('The server negotiated an unsupported protocol.');
                }

                $socket->write($head->toString());
                $buffer = new Buffer();
                $complete = $head->length === 0;
                $response = async(function (Group $group) use ($socket, $body, $head, $buffer, &$complete) {
                    if (!$complete) {
                        $group->daemon(static function () use ($socket, $body, $head, &$complete) {
                            self::writeBody($socket, $body, $head);
                            $complete = true;
                        }, 'HTTP client upload');
                    }

                    return ResponseHead::read($buffer, $socket, $head->method, $this->config->maxResponseHeadBytes);
                }, 'HTTP client exchange');
            } finally {
                $body->close();
            }

            return $this->readResponse($socket, $response, $buffer, $complete, $origin, $slot);
        } catch (\Throwable $error) {
            $socket?->close();
            $slot?->release();

            throw $error;
        }
    }

    private static function writeBody(Socket $socket, BodyReader $body, RequestHead $head): void
    {
        $remaining = $head->length;

        while ($head->framing !== Framing::None && ($remaining === null || $remaining > 0)) {
            $bytes = $body->read($remaining === null ? self::UPLOAD_CHUNK_SIZE : min(self::UPLOAD_CHUNK_SIZE, $remaining));

            if ($bytes === null) {
                if ($remaining !== null) {
                    throw new ReadFailed('The request body ended before its declared length.');
                }

                break;
            }

            self::writeUpload($socket, $head->framing === Framing::Chunked ? encodeChunk($bytes) : $bytes);

            if ($remaining !== null) {
                $remaining -= \strlen($bytes);
            }
        }

        if ($head->framing === Framing::Chunked) {
            self::writeUpload($socket, encodeLastChunk($body->trailers()));
        }
    }

    private static function writeUpload(Socket $socket, string $bytes): void
    {
        $chunk = $bytes;
        $offset = 0;

        while ($chunk !== '') {
            $offset += $socket->writeSome($chunk);
            $chunk = substr($bytes, $offset, self::UPLOAD_CHUNK_SIZE);
        }
    }

    private function readResponse(
        Socket $socket,
        ResponseHead $head,
        Buffer $buffer,
        bool $uploaded,
        string $origin,
        Lock $slot,
    ): Response {
        if ($head->status === 101) {
            throw new MalformedMessage('The server switched protocols without an upgrade request.');
        }

        $pool = \WeakReference::create($this->pool);
        $release = static function (Socket $socket, bool $complete) use ($pool, $origin, $buffer, $head, $slot, $uploaded) {
            $owner = $pool->get();

            if ($complete && $uploaded && $owner !== null && $head->isPersistent && $buffer->count() === 0) {
                $owner->release($origin, $socket);
            } else {
                $socket->close();
            }

            // Lock also releases the permit when this one-shot callback drops its last reference.
            // @infection-ignore MethodCallRemoval
            $slot->release();
        };

        if ($head->length === 0) {
            $release($socket, true);

            return new Response(status: $head->status, headers: $head->headers);
        }

        $reader = match (true) {
            $head->length !== null => new FixedLengthReader(
                buffer: $buffer,
                reader: $socket,
                size: $head->length,
            ),
            $head->framing === Framing::Chunked => new ChunkedReader($buffer, $socket),
            default => new UntilCloseReader($buffer, $socket),
        };

        return new Response(
            status: $head->status,
            headers: $head->headers,
            body: new ResponseBody($reader, $socket, $release),
        );
    }
}
