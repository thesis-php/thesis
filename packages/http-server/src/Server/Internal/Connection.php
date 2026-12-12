<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Psr\Clock\ClockInterface;
use Thesis\Async\Task;
use Thesis\Dispatcher;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\ContentDecoder;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\Event;
use Thesis\Http\Server\Internal\Http1\RequestHead;
use Thesis\Http\Server\RequestIdGenerator;
use Thesis\Io\Buffer;
use Thesis\Io\Reader;
use Thesis\Io\ReadFailed;
use Thesis\Io\UnexpectedEof;
use Thesis\Io\Writer;
use Thesis\Net\Socket;
use Thesis\Net\SocketClosed;
use Thesis\Time\WallClock;
use function Thesis\Async\queue;
use function Thesis\Io\close;

/**
 * @internal
 * @phpstan-import-type Handler from \Thesis\Http\Server
 */
final class Connection
{
    /**
     * @var ?non-negative-int null allows unlimited requests
     */
    private ?int $requestsRemaining;

    /**
     * @var ?Task<void> the listener's task serving this connection
     */
    public ?Task $task = null;

    private bool $recheckOnNextRequest = false;

    private ?Exchange $exchange = null;

    private readonly Buffer $buffer;

    private readonly ResponseWriter $output;

    public bool $canAcceptNextRequest {
        get => $this->requestsRemaining !== 0;
    }

    public function __construct(
        private readonly Reader $input,
        Writer $output,
        private readonly Config $config,
        private readonly ?SocketDeadlines $idle = null,
        ?SocketDeadlines $writes = null,
        private readonly ?Dispatcher $requestStarted = null,
        private readonly ?Dispatcher $requestEnded = null,
        private readonly Dispatcher $dispatcher = new Dispatcher(),
        ClockInterface $clock = new WallClock(),
    ) {
        $this->buffer = new Buffer();
        $this->requestsRemaining = $config->maxRequestsPerConnection;
        $this->output = new ResponseWriter($output, $config->writeTimeout, $writes, $clock);
    }

    /**
     * Serve HTTP/1 requests on one connection. The caller closes the connection in a finally block.
     * A handler failure before the final head gets a 500 response and still propagates to the caller.
     *
     * @param Handler $handler
     * @param 'http'|'https' $scheme
     * @param Codings<ContentDecoder> $decoders
     */
    public function run(
        Context $context,
        callable $handler,
        string $scheme = 'http',
        bool $fromTrustedProxy = false,
        Codings $decoders = new Codings([]),
        RequestIdGenerator $requestIdGenerator = new RequestIdGenerator\FromHeader(),
    ): void {
        $socket = $this->input instanceof Socket ? $this->input : null;
        $this->recheckOnNextRequest = $socket !== null && $this->task !== null;

        $headReader = new HeadReader(
            buffer: $this->buffer,
            input: $this->input,
            config: $this->config,
            scheme: $scheme,
            idle: $this->idle,
            fromTrustedProxy: $fromTrustedProxy,
        );
        $reused = false;
        $bodyInput = null;

        while (true) {
            $head = $this->readHead($headReader, $reused);

            if ($head === null || $this->requestsRemaining === 0) {
                return;
            }

            if ($this->requestsRemaining !== null) {
                --$this->requestsRemaining;
            }

            try {
                $bodyInput ??= new BodyInput(
                    buffer: $this->buffer,
                    input: $this->input,
                    idleTimeout: $this->config->bodyIdleTimeout,
                    maxBodyBytes: $this->config->maxBodyBytes,
                    minBytesPerSecond: $this->config->minBodyBytesPerSecond,
                );
                $exchange = $this->exchange = new Exchange($head, $bodyInput, $this->output, $this, $socket);
                // Only the exchange needs this head. A long head must be released before the next idle wait.
                unset($head);

                if ($this->config->minBodyBytesPerSecond !== null) {
                    $bodyInput = null;
                }

                if ($this->recheckOnNextRequest) {
                    $this->scheduleDisconnectProbe();
                    $this->recheckOnNextRequest = false;
                }
                $canReuse = $exchange->run(
                    handler: $handler,
                    context: $context,
                    config: $this->config,
                    decoders: $decoders,
                    requestIdGenerator: $requestIdGenerator,
                    requestStarted: $this->requestStarted,
                    requestEnded: $this->requestEnded,
                );
            } finally {
                $this->exchange = null;
                unset($exchange);
            }

            if (!$canReuse || $this->requestsRemaining === 0) {
                return;
            }

            $reused = true;
        }
    }

    private function scheduleDisconnectProbe(): void
    {
        // TLS may already have buffered bytes without another event from the kernel.
        queue($this->probeDisconnect(...));
    }

    private function probeDisconnect(): void
    {
        if ($this->task === null) {
            return;
        }

        $exchange = $this->exchange;

        if ($exchange !== null && !$exchange->isBodyComplete) {
            $exchange->onBodyComplete($this->scheduleDisconnectProbe(...));

            return;
        }

        if ($exchange !== null && $this->buffer->count() === 0) {
            \assert($this->input instanceof Socket);

            try {
                $bytes = $this->input->tryRead(1);
            } catch (SocketClosed) {
                return;
            } catch (UnexpectedEof|ReadFailed) {
                $this->task->cancel();

                return;
            }

            if ($bytes === null) {
                $this->input->onReadHangUp($this->probeDisconnect(...));

                return;
            }

            $this->buffer->write($bytes);
        }

        $this->recheckOnNextRequest = true;
    }

    public function stop(): void
    {
        $this->requestsRemaining = 0;

        if ($this->exchange === null) {
            $this->close();
        }
    }

    public function close(): void
    {
        $this->requestsRemaining = 0;

        $this->task = null;
        $this->recheckOnNextRequest = false;
        close($this->input);
        $this->output->close();
    }

    private function readHead(HeadReader $headReader, bool $isKeepAlive): ?RequestHead
    {
        if ($this->requestsRemaining === 0) {
            return null;
        }

        try {
            return $headReader->read($isKeepAlive);
        } catch (MalformedMessage $error) {
            $this->dispatcher->dispatch(new Event\RequestHeadRejected($error->status, $error->getMessage()));
            $this->output->writeRejectedHead($error->status);

            return null;
        }
    }
}
