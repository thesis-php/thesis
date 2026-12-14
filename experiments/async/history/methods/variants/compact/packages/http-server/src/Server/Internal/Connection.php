<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Psr\Clock\ClockInterface;
use Thesis\Async\Internal\Suspension;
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
use Thesis\Io\IoException;
use Thesis\Io\Reader;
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

    private ?HeadReader $reader = null;

    private ?BodyInput $bodyInput = null;

    public ?Socket $socket {
        get => $this->input instanceof Socket ? $this->input : null;
    }

    public ?Suspension $waiting {
        get => $this->reader?->pending;
    }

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
        bool $canPark = false,
    ): void {
        $socket = $this->input instanceof Socket ? $this->input : null;
        // The listener assigns tasks only to sockets. A standalone socket's probe would return without a task.
        // @infection-ignore LogicalAnd
        $reused = $this->waiting !== null;

        if (!$reused) {
            $this->recheckOnNextRequest = $socket !== null && $this->task !== null;
        }

        $headReader = $this->reader ?? new HeadReader(
            buffer: $this->buffer,
            input: $this->input,
            config: $this->config,
            scheme: $scheme,
            idle: $this->idle,
            fromTrustedProxy: $fromTrustedProxy,
        );
        $bodyInput = $this->bodyInput;
        $this->reader = null;
        $this->bodyInput = null;

        while (true) {
            $head = $this->readHead($headReader, $reused, $canPark);

            if ($head instanceof Suspension) {
                $this->reader = $headReader;
                $this->bodyInput = $bodyInput;

                return;
            }

            if ($head === null || $this->requestsRemaining === 0) {
                return;
            }

            if ($this->requestsRemaining !== null) {
                --$this->requestsRemaining;
            }

            try {
                // The rate allowance resets below. The head reader yields before the next exchange,
                // so the input's per-tick probe allowance resets whether it is reused or recreated.
                // @infection-ignore AssignCoalesce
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

            if (!$canReuse) {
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
            // A queued probe can survive close(). The socket is closed and the next request will never use the result.
            // @infection-ignore ReturnRemoval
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
                // Any bytes read here go back into the head buffer. Reading two would only prefetch another byte.
                // @infection-ignore IncrementInteger
                $bytes = $this->input->tryRead(1);
            } catch (SocketClosed) {
                return;
            } catch (IoException) {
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
        close($this->input);
        $this->output->close();
    }

    private function readHead(HeadReader $headReader, bool $isKeepAlive, bool $canPark): null|RequestHead|Suspension
    {
        // A stop during an idle wait still needs to release the read and its deadline.
        if ($headReader->pending === null && $this->requestsRemaining === 0) {
            return null;
        }

        try {
            return $headReader->read($isKeepAlive, $canPark);
        } catch (MalformedMessage $error) {
            $this->dispatcher->dispatch(new Event\RequestHeadRejected($error->status, $error->getMessage()));
            $this->output->writeRejectedHead($error->status);

            return null;
        }
    }
}
