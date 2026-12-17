<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Async\Cancelled;
use Thesis\Dispatcher;
use Thesis\Http\BodyReader;
use Thesis\Http\ContentCoding\DecodingFailed;
use Thesis\Http\ContentCoding\Internal\Codings;
use Thesis\Http\ContentDecoder;
use Thesis\Http\Internal\Http1\ChunkedReader;
use Thesis\Http\Internal\Http1\FixedLengthReader;
use Thesis\Http\Internal\Http1\Framing;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Internal\Http1\Version;
use Thesis\Http\Method;
use Thesis\Http\Server\Config;
use Thesis\Http\Server\Context;
use Thesis\Http\Server\ErrorHandler;
use Thesis\Http\Server\Event;
use Thesis\Http\Server\Internal\Http1\RequestHead;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\RequestIdGenerator;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;
use Thesis\Io\ReadFailed;
use Thesis\Io\UnexpectedEof;
use Thesis\Net\Socket;
use Thesis\Suppressed;
use function Thesis\Async\now;
use const Thesis\Http\EMPTY_BODY;

/**
 * @internal
 * @phpstan-import-type Handler from \Thesis\Http\Server
 */
final class Exchange
{
    private null|ChunkedReader|FixedLengthReader $decoder = null;

    private ?TransportBodyReader $bodyReader = null;

    private ?ContinueResponse $continue = null;

    private ?Response $response = null;

    private ?int $status = null;

    private bool $isResponseWritten = false;

    public bool $isBodyComplete {
        get => match (true) {
            $this->decoder === null => true,
            $this->decoder instanceof ChunkedReader => $this->decoder->isComplete,
            $this->decoder instanceof FixedLengthReader => $this->decoder->remaining === 0,
        };
    }

    public function __construct(
        private readonly RequestHead $head,
        private readonly BodyInput $input,
        private readonly ResponseWriter $output,
        private readonly Connection $connection,
        private readonly ?Socket $socket,
    ) {}

    /**
     * @param Handler $handler
     * @param Codings<ContentDecoder> $decoders
     */
    public function run(
        callable $handler,
        Context $context,
        Config $config,
        Codings $decoders,
        RequestIdGenerator $requestIdGenerator,
        ?Dispatcher $requestStarted,
        ?Dispatcher $requestEnded,
    ): bool {
        if ($requestEnded !== null) {
            $startedAt = now();
        }

        $expect = $this->head->expect;
        $rejection = match (true) {
            $this->head->length !== null && $this->head->length > $this->input->maxBodyBytes => Status::CONTENT_TOO_LARGE,
            $expect !== null && strcasecmp($expect, '100-continue') !== 0 => Status::EXPECTATION_FAILED,
            default => null,
        };

        $layers = [];
        $encoding = $this->head->contentEncoding;

        if ($rejection === null && $encoding !== null) {
            foreach (explode(',', $encoding) as $token) {
                $token = trim($token);

                if ($token === '' || strcasecmp($token, 'identity') === 0) {
                    continue;
                }

                $decoder = $decoders->byName[$decoders->canonical($token) ?? ''] ?? null;

                if ($decoder === null || \count($layers) >= $config->maxCodingLayers) {
                    $rejection = Status::UNSUPPORTED_MEDIA_TYPE;
                    $layers = [];
                    break;
                }

                $layers[] = $decoder;
            }
        }

        if ($rejection === null && $this->head->length !== 0) {
            $this->prepareBody($expect);
        }

        $body = $this->bodyReader ?? $this->decoder ?? EMPTY_BODY;

        try {
            while ($layers !== []) {
                $body = array_pop($layers)->decode($body, $config->maxBodyBytes);
            }
        } catch (DecodingFailed $error) {
            $body->close();
            $body = EMPTY_BODY;
            $rejection = $error->status;
        } catch (\Throwable $error) {
            $body->close();

            throw $error;
        }

        $request = new Request(
            method: $this->head->method,
            uri: $this->head->uri,
            headers: $this->head->requestHeaders,
            body: $body,
            localAddress: $this->socket?->localAddress,
            remoteAddress: $this->socket?->remoteAddress,
            tls: $this->socket?->tls,
            clientIp: $this->head->clientIp,
            id: $requestIdGenerator,
        );

        try {
            $requestStarted?->dispatch(new Event\RequestStarted($request));

            if ($rejection !== null) {
                $this->writeError($rejection, $rejection === Status::UNSUPPORTED_MEDIA_TYPE
                    ? ['accept-encoding' => implode(', ', array_keys($decoders->byName))]
                    : []);

                return false;
            }

            return $this->handle($handler, $request, $context);
        } finally {
            try {
                $body->close();
            } finally {
                if ($requestEnded !== null) {
                    $requestEnded->dispatch(new Event\RequestEnded(
                        request: $request,
                        status: $this->status,
                        isResponseWritten: $this->isResponseWritten,
                        duration: now()->sub($startedAt),
                        response: $this->response,
                    ));
                }
            }
        }
    }

    /**
     * @param Handler $handler
     */
    private function handle(callable $handler, Request $request, Context $context): bool
    {
        $body = null;

        try {
            $response = $handler($request, $context);
            $body = $response->takeBody();

            return $this->sendResponse($response, $body, $request);
        } catch (Cancelled $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->handleFailure($error, $request, $context->errorHandler);

            return false;
        } finally {
            $body?->close();
        }
    }

    /**
     * @param \Closure(): void $notify
     */
    public function onBodyComplete(\Closure $notify): void
    {
        if ($this->decoder !== null) {
            $this->decoder->onComplete = $notify;
        }
    }

    private function prepareBody(?string $expect): void
    {
        $this->continue = $this->head->version === Version::Http11 && $expect !== null && $this->head->length !== 0
            ? new ContinueResponse($this->output)
            : null;
        $this->decoder = $this->input->decode($this->head->length);

        if ($this->decoder instanceof ChunkedReader) {
            $this->bodyReader = new TransportBodyReader(
                body: $this->decoder,
                continue: $this->continue,
                remaining: $this->input->maxBodyBytes,
            );
        } elseif ($this->decoder !== null && ($this->continue !== null || !$this->decoder->isFullyBuffered)) {
            $this->bodyReader = new TransportBodyReader($this->decoder, $this->continue);
        }
    }

    private function sendResponse(Response $response, BodyReader $body, Request $request): bool
    {
        if ($this->continue?->failure !== null) {
            throw $this->continue->failure;
        }

        if ($this->bodyReader?->failure !== null) {
            throw $this->bodyReader->failure;
        }

        if ($response->status < 200 || ($this->head->method === Method::CONNECT && $response->status < 300)) {
            throw new \ValueError('The handler must return a final response without a protocol switch.');
        }

        [$reply, $bytes] = $this->output->encodeHead(
            response: $response,
            body: $body,
            request: $this->head,
            isPersistent: $this->connection->canAcceptNextRequest,
        );
        $first = null;
        $isEcho = $body === ($this->bodyReader ?? $this->decoder);

        if ($this->continue !== null && $this->continue->isPending && $reply->length !== 0) {
            if ($isEcho) {
                // The client may abandon the body on seeing a final head before it has sent any bytes.
                $first = ResponseWriter::readBody($body, $reply->length);
            } elseif ($response->status < Status::BAD_REQUEST && !$body->isBuffered) {
                // A streaming response may read from the request only after producing response bytes.
                $this->continue->send();
            }
        }

        $ignoresBody = $reply->length === 0 || $body->isBuffered;
        $bufferedInput = $this->decoder instanceof FixedLengthReader && $this->decoder->isFullyBuffered
            ? $this->decoder
            : null;
        $mustClose = $this->continue?->isPending === true || !$this->connection->canAcceptNextRequest
            || ($ignoresBody && !$this->isBodyComplete && ($bufferedInput === null || $request->body->isClaimed));

        $reframe = $reply->isPersistent && $mustClose;

        if ($reframe) {
            [$reply, $bytes] = $this->output->encodeHead($response, $body, $this->head, isPersistent: false);
        }

        // The clock or a body property can suspend while the replacement head is encoded.
        $buffered = $reply->framing === Framing::Chunked
            ? !$reframe && $ignoresBody
            : $isEcho && $this->decoder instanceof FixedLengthReader && $this->decoder->isFullyBuffered;
        $this->continue?->commit();
        $this->response = $response;
        $this->status = $response->status;
        $this->output->writeResponse(
            body: $body,
            head: $reply,
            bytes: $bytes,
            first: $first,
            buffered: $buffered,
        );

        $this->isResponseWritten = true;

        // A streaming response can claim the request body during writeResponse().
        if ($reply->isPersistent && $bufferedInput !== null && !$request->body->isClaimed) {
            $request->body->takeReader();
            $bufferedInput->skipBuffered();
        }

        return $reply->isPersistent && $this->isBodyComplete;
    }

    private function handleFailure(\Throwable $error, Request $request, ErrorHandler $errorHandler): void
    {
        if ($this->status !== null) {
            throw $error;
        }

        if ($this->continue?->failure !== null) {
            throw $this->continue->failure;
        }

        $failure = $this->bodyReader?->failure;

        if ($error instanceof DecodingFailed || $error instanceof MalformedMessage) {
            $this->writeError($error->status);

            return;
        }

        if ($failure instanceof MalformedMessage) {
            $this->writeError($failure->status);

            return;
        }

        if ($failure instanceof ReadFailed && $failure->getPrevious() instanceof UnexpectedEof) {
            $this->writeError(Status::BAD_REQUEST);

            return;
        }

        if ($failure !== null) {
            throw $failure;
        }

        $this->continue?->commit();
        $this->status = Status::INTERNAL_SERVER_ERROR;
        $this->writeServerError($request, $errorHandler, $error);

        throw $error;
    }

    private function writeServerError(Request $request, ErrorHandler $errorHandler, \Throwable $failure): void
    {
        $body = null;

        try {
            try {
                $response = $errorHandler->handleError(Status::INTERNAL_SERVER_ERROR, $request);
                $body = $response->takeBody();
                [$reply, $bytes] = $this->output->encodeHead($response, $body, $this->head, isPersistent: false);
            } catch (\Throwable $error) {
                self::recordResponseFailure($failure, $error);
                $this->writeError(Status::INTERNAL_SERVER_ERROR);

                return;
            }

            $this->response = $response;
            $this->status = $response->status;
            $this->output->writeResponse($body, $reply, $bytes);
            $this->isResponseWritten = true;
        } catch (\Throwable $error) {
            self::recordResponseFailure($failure, $error);
        } finally {
            try {
                $body?->close();
            } catch (\Throwable $error) {
                self::recordResponseFailure($failure, $error);
            }
        }
    }

    private static function recordResponseFailure(\Throwable $failure, \Throwable $error): void
    {
        if ($error instanceof Cancelled) {
            throw $error;
        }

        Suppressed::add($failure, $error);
    }

    /**
     * @param int<400, 599> $status
     * @param array<non-empty-string, string> $headers
     */
    private function writeError(int $status, array $headers = []): void
    {
        $this->status = $status;
        $this->response = new Response($status, headers: $headers);
        [, $bytes] = $this->output->encodeHead(
            response: $this->response,
            body: $this->response->takeBody(),
            request: $this->head,
            isPersistent: false,
        );
        $this->output->write($bytes);
        $this->isResponseWritten = true;
    }
}
