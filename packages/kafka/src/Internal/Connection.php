<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\Once;
use Thesis\Async\OnceCancelled;
use Thesis\Async\TimedOut;
use Thesis\Io\IoException;
use Thesis\Kafka\Config;
use Thesis\Kafka\Config\Endpoint;
use Thesis\Kafka\Exception;
use Thesis\Kafka\Exception\ConnectionClosed;
use Thesis\Kafka\Exception\ConnectionFailed;
use Thesis\Kafka\Exception\MalformedResponse;
use Thesis\Kafka\Exception\NoCompatibleRequestVersion;
use Thesis\Kafka\Exception\NoCompatibleSaslMechanism;
use Thesis\Kafka\Exception\ProtocolError;
use Thesis\Kafka\Exception\SaslAuthenticationFailed;
use Thesis\Kafka\Exception\UnexpectedValue;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Errors;
use Thesis\Kafka\Protocol\Generated;
use Thesis\Kafka\Protocol\Reader;
use Thesis\Kafka\Protocol\Writer;
use Thesis\Kafka\SASL;
use Thesis\Net\Socket;
use function Thesis\Async\timeout;
use function Thesis\Async\timeoutOr;
use function Thesis\Time\ns;

/**
 * One connection to a broker over one socket. A daemon of the client's group reads the responses and gives each
 * to the request with its correlation id. A request is written by the task that calls {@see call()}.
 * A closed connection is never reused: the broker opens a new one.
 *
 * @internal
 */
final class Connection
{
    /**
     * The largest response frame that the client accepts. A Fetch of this client asks for 50 MiB by default.
     * A broker caps a response with fetch.max.bytes (55 MiB by default) and accepts a request of at most
     * socket.request.max.bytes (100 MiB by default), so a record batch is not larger.
     * A larger frame length is garbage, and the client must not buffer it.
     */
    private const int MAX_FRAME_BYTES = 1024 * 1024 * 1024;
    private const int READ_BYTES = 64 * 1024;
    private const int MAX_CORRELATION_ID = 0x7F_FF_FF_FF;

    /**
     * Connects to the broker, starts the reader in $group, negotiates the request versions and authenticates.
     * Closes the socket if a step fails. The caller bounds the call with `timeout()`.
     *
     * @throws ConnectionFailed if the TCP connection or the TLS handshake fails
     * @throws SaslAuthenticationFailed
     * @throws Exception
     */
    public static function open(
        Group $group,
        Config $config,
        Endpoint $endpoint,
        ContextLogger $logger,
        TransactionProtocol $transactions = new TransactionProtocol(),
    ): self {
        try {
            $socket = Socket::connect($endpoint->host, $endpoint->port, $config->tls);
        } catch (IoException $exception) {
            throw new ConnectionFailed($endpoint, $exception);
        }

        $connection = new self(
            socket: $socket,
            transactions: $transactions,
            config: $config,
            endpoint: $endpoint,
            // @infection-ignore-all
            logger: $logger->with(['component' => 'connection', 'host' => $endpoint->host, 'port' => $endpoint->port]),
        );

        try {
            $group->daemon($connection->read(...), label: "kafka reader {$endpoint}");
            $connection->negotiateVersions();
        } catch (\Throwable $exception) {
            $connection->close();

            throw $exception;
        }

        try {
            $connection->authenticate();
        } catch (\Throwable $exception) {
            // @infection-ignore-all
            $logger->error('authentication failed', [
                'host' => $endpoint->host,
                'port' => $endpoint->port,
                'exception' => $exception,
            ]);

            $connection->close();

            if ($exception instanceof ProtocolError) {
                $authenticationErrors = $exception->errors->ofCode(ErrorCode::SaslAuthenticationFailed);

                if ($authenticationErrors !== []) {
                    throw new SaslAuthenticationFailed($authenticationErrors[0]->message());
                }
            }

            throw $exception;
        }

        return $connection;
    }

    /**
     * Why the connection is closed, null while it is open.
     */
    public private(set) ?Exception $closed = null;

    /**
     * When to authenticate again, as nanoseconds of {@see nowNs()}. Null if the SASL session does not expire.
     */
    public private(set) ?int $sessionExpiresAtNs = null;

    /**
     * Requests that wait for a response, by correlation id. A request that stops waiting removes itself:
     * its response, if it still arrives, is dropped by the reader.
     *
     * @var array<positive-int, Connection\PendingRequest<*>>
     */
    private array $pending = [];

    /**
     * @var list<\Closure(Exception): void>
     */
    private array $onClose = [];

    /**
     * The authentication in progress, shared by the requests that found the SASL session expired.
     *
     * @var ?Once<null>
     */
    private ?Once $reauthentication = null;

    /**
     * The {@see nowNs()} of the last bytes read from the socket.
     */
    private int $lastReadAtNs;

    private ?int $throttledUntilNs = null;

    /**
     * @var ?Deferred<null>
     */
    private ?Deferred $shutdownSignal = null;

    /**
     * @var int<0, self::MAX_CORRELATION_ID>
     */
    private int $correlationId = 0;

    private readonly NegotiatedVersions $versions;

    private function __construct(
        private readonly Socket $socket,
        private readonly TransactionProtocol $transactions,
        private readonly Config $config,
        public readonly Endpoint $endpoint,
        private readonly ContextLogger $logger,
    ) {
        $this->versions = new NegotiatedVersions();
        $this->lastReadAtNs = nowNs();
    }

    /**
     * Sends the request and waits for its response. A cancelled caller only stops waiting: the request
     * may already be on the wire, and its response is dropped.
     *
     * @template R of Generated\Response
     * @param Connection\Call<R> $call
     * @param ?RequestLimit $limit the time limit this call belongs to, see {@see closeIfSilentSince()}
     * @return ($reply is Connection\Reply::Expected ? R : null)
     * @throws Exception
     */
    public function call(
        Connection\Call $call,
        Connection\Reply $reply = Connection\Reply::Expected,
        ?RequestLimit $limit = null,
    ): mixed {
        $apiKey = $call->request->apiKey();

        // A timeout before the write says nothing about the health of the socket.
        if ($this->throttledUntilNs !== null) {
            $this->awaitQuota();
        }

        // Once the SASL session has expired, the next ordinary request waits until the connection
        // is authenticated again (KIP-368).
        $this->reauthenticate($apiKey);

        if ($this->closed !== null) {
            throw new ConnectionClosed("Connection is closed: {$this->endpoint}.");
        }

        // Only the ApiVersions handshake names its versions: the negotiated versions are not known before it.
        $requestVersion = $call->requestVersion
            ?? $this->versions->versionOf($apiKey)
            ?? throw new NoCompatibleRequestVersion($apiKey);
        $requestVersion = $this->transactions->version($call->request, $requestVersion);

        /** @var Deferred<R> */
        $deferred = new Deferred();
        $id = $this->nextCorrelationId();

        if ($reply === Connection\Reply::Expected) {
            $this->pending[$id] = new Connection\PendingRequest(
                request: $call->request,
                deferred: $deferred,
                requestVersion: $requestVersion,
                responseVersion: $call->responseVersion ?? $requestVersion,
            );
        }

        if ($limit !== null) {
            $limit->connection = $this;
        }

        try {
            $this->socket->write($this->frame($call->request, $id, $requestVersion));

            if ($reply === Connection\Reply::None) {
                return null;
            }

            return $deferred->await();
        } catch (IoException $exception) {
            $reason = $this->failure($exception);
            $this->shutdown($reason);

            throw $reason;
        } catch (ConnectionClosed $exception) {
            // @infection-ignore-all
            $this->logger->debug('request aborted by connection close', [
                'correlationId' => $id,
                'apiKey' => $apiKey->name,
                'apiVersion' => $requestVersion,
                'reason' => $exception->getMessage(),
            ]);

            throw $exception;
        } catch (Exception $exception) {
            // @infection-ignore-all
            $this->logger->error('receive response error', [
                'correlationId' => $id,
                'apiKey' => $apiKey->name,
                'apiVersion' => $requestVersion,
                'exception' => $exception,
            ]);

            throw $exception;
        } finally {
            unset($this->pending[$id]);
        }
    }

    private function awaitQuota(): void
    {
        while ($this->closed === null && $this->throttledUntilNs !== null) {
            $remaining = $this->throttledUntilNs - nowNs();

            if ($remaining <= 0) {
                $this->throttledUntilNs = null;

                return;
            }

            // A pipelined response may extend the wait. Closing wakes every caller at once.
            $this->shutdownSignal ??= new Deferred();
            timeoutOr(ns($remaining), $this->shutdownSignal->await(...));
        }
    }

    /**
     * Closes the connection if nothing has come from the broker since $sinceNs: no answer to the request
     * whose time limit has ended and none to other requests. Such a connection is probably half-open.
     * A cancelled caller proves nothing, so only an expired time limit of a request calls this.
     *
     * @param int $sinceNs nanoseconds of {@see nowNs()}
     */
    public function closeIfSilentSince(int $sinceNs): void
    {
        if ($this->closed !== null || $this->lastReadAtNs >= $sinceNs) {
            return;
        }

        // @infection-ignore-all
        $this->logger->warning('connection does not answer, closing it');

        $this->close();
    }

    /**
     * @param \Closure(Exception): void $callback called once with the reason when the connection closes
     * @throws ConnectionClosed
     */
    public function onClose(\Closure $callback): void
    {
        if ($this->closed !== null) {
            throw new ConnectionClosed('Connection is closed.');
        }

        $this->onClose[] = $callback;
    }

    public function close(): void
    {
        $this->shutdown(new ConnectionClosed("Connection closed locally: {$this->endpoint}."));
    }

    /**
     * Starts with ApiVersions v4 and falls back once to v0, which every broker answers.
     * The versions are negotiated per connection (KIP-511).
     *
     * @throws Exception
     */
    private function negotiateVersions(): void
    {
        $request = new Generated\ApiVersionsRequest(
            clientSoftwareName: $this->config->clientSoftwareName,
            clientSoftwareVersion: $this->config->clientSoftwareVersion,
        );

        foreach ([4, 0] as $version) {
            $response = $this->call(new Connection\Call($request, requestVersion: $version, responseVersion: 0));
            $error = ErrorCode::tryFrom($response->errorCode) ?? ErrorCode::UnknownServerError;

            if ($error === ErrorCode::None) {
                $this->versions->seed(...$response->apiKeys);
                $this->transactions->negotiate($response->finalizedFeatures);

                return;
            }

            if ($error !== ErrorCode::UnsupportedVersion || $version === 0) {
                throw new ProtocolError(Errors::for($response));
            }
        }
    }

    /**
     * @throws Exception
     */
    private function authenticate(): void
    {
        $authenticators = $this->config->sasl->authenticators ?? [];

        if ($authenticators === []) {
            return;
        }

        $supported = [];

        // The client names a mechanism in SaslHandshake. The authenticators are tried in order. When the broker
        // answers UNSUPPORTED_SASL_MECHANISM with its list of mechanisms, the rest is filtered by that list.
        foreach ($authenticators as $authenticator) {
            if ($supported !== [] && !\in_array($authenticator->mechanism(), $supported, strict: true)) {
                continue;
            }

            $response = $this->call(new Connection\Call(
                new Generated\SaslHandshakeRequest(mechanism: $authenticator->mechanism()),
            ));
            $error = ErrorCode::tryFrom($response->errorCode) ?? ErrorCode::UnknownServerError;

            if ($error === ErrorCode::None) {
                $this->exchange($authenticator);
                // @infection-ignore-all
                $this->logger->info('authenticated', ['mechanism' => $authenticator->mechanism()]);

                return;
            }

            if ($error !== ErrorCode::UnsupportedSaslMechanism) {
                throw new ProtocolError(Errors::for($response));
            }

            $supported = $response->mechanisms;
        }

        throw new NoCompatibleSaslMechanism(
            array_map(static fn(SASL\Authenticator $authenticator) => $authenticator->mechanism(), $authenticators),
            $supported,
        );
    }

    /**
     * The challenge and response loop over SaslAuthenticate. PLAIN ends in one round trip, SCRAM asks for more.
     *
     * @throws Exception
     */
    private function exchange(SASL\Authenticator $authenticator): void
    {
        $session = $authenticator->authenticate();
        $exchange = $session->start();
        $step = 0;
        $startedAtNs = nowNs();
        $lifetimeMs = 0;

        while ($exchange->message !== null) {
            $startedAtNs = nowNs();
            $response = $this->call(new Connection\Call(
                new Generated\SaslAuthenticateRequest(authBytes: $exchange->message),
            ));

            if ($response->errorCode !== 0) {
                throw new ProtocolError(Errors::for($response));
            }

            $lifetimeMs = $response->sessionLifetimeMs;

            if ($exchange->state === SASL\State::Done) {
                break;
            }

            $exchange = $session->challenge(++$step, $response->authBytes);
        }

        $this->sessionExpiresAtNs = $lifetimeMs > 0
            ? sessionExpiration($startedAtNs, roundTripNs: max(nowNs() - $startedAtNs, 0), lifetimeMs: $lifetimeMs)
            : null;
    }

    /**
     * @throws Exception
     */
    private function reauthenticate(Generated\ApiKey $apiKey): void
    {
        // The authentication itself must pass: it would wait for itself.
        if ($apiKey === Generated\ApiKey::SaslHandshake || $apiKey === Generated\ApiKey::SaslAuthenticate) {
            return;
        }

        if ($this->sessionExpiresAtNs === null || $this->sessionExpiresAtNs > nowNs()) {
            return;
        }

        // The first caller runs the exchange, the others wait for it. If that caller is cancelled,
        // one of the others runs the exchange again.
        $this->reauthentication ??= new Once($this->runReauthentication(...), retryOnCancel: true);

        try {
            $this->reauthentication->await();
        } catch (OnceCancelled) {
            throw new ConnectionClosed("Re-authentication was interrupted: {$this->endpoint}.");
        }
    }

    /**
     * @throws Exception
     */
    private function runReauthentication(): null
    {
        try {
            // The exchange is shared by all waiting callers, so it has its own time limit.
            timeout($this->config->requestTimeout, $this->authenticate(...));
        } catch (TimedOut) {
            $this->close();

            throw new ConnectionClosed("Re-authentication timed out: {$this->endpoint}.");
        } catch (Cancelled $cancelled) {
            // A part of the exchange is on the wire: the next caller starts it anew on this connection.
            throw $cancelled;
        } catch (\Throwable $exception) {
            // Only a failed exchange closes the connection.
            $this->close();

            throw $exception;
        } finally {
            $this->reauthentication = null;
        }

        return null;
    }

    /**
     * Reads frames until the socket is closed, by the broker or by {@see close()}, or a read fails.
     * Gives the reason to every waiting request and never throws it into the group.
     */
    private function read(): void
    {
        $bytes = '';
        $reason = null;

        try {
            while (null !== $chunk = $this->socket->read(self::READ_BYTES)) {
                $this->lastReadAtNs = nowNs();
                $bytes .= $chunk;
                $offset = 0;

                while (\strlen($bytes) - $offset >= 4) {
                    /** @var array{1: non-negative-int} */
                    $header = unpack('N', $bytes, $offset);
                    $length = $header[1];

                    if ($length > self::MAX_FRAME_BYTES) {
                        throw new UnexpectedValue(\sprintf(
                            'Response frame of %d bytes is larger than the limit of %d bytes.',
                            $length,
                            self::MAX_FRAME_BYTES,
                        ));
                    }

                    if (\strlen($bytes) - $offset - 4 < $length) {
                        break;
                    }

                    // Keep the length prefix so a single complete frame can reuse the input string.
                    $this->dispatch(substr($bytes, $offset, 4 + $length));
                    $offset += 4 + $length;
                }

                if ($offset > 0) {
                    $bytes = substr($bytes, $offset);
                }
            }

            $reason = new ConnectionClosed("Connection closed by the broker: {$this->endpoint}.");
        } catch (IoException|Exception $exception) {
            // Without the cause the waiting requests would get only "connection closed".
            $reason = $this->failure($exception);
        } finally {
            $this->shutdown($reason ?? new ConnectionClosed("Connection is stopped: {$this->endpoint}."));
        }
    }

    /**
     * @throws Exception if the frame has no correlation id
     */
    private function dispatch(string $frame): void
    {
        $reader = new Reader($frame);
        $reader->reset(4);
        $correlationId = $reader->readInt32();
        $request = $this->pending[$correlationId] ?? null;

        // The request has stopped waiting, or the broker misbehaves: the response is dropped.
        if ($request === null) {
            return;
        }

        unset($this->pending[$correlationId]);

        $apiKey = $request->request->apiKey();
        $versions = [$request->requestVersion];

        // A broker may answer ApiVersions v4 with a body of v0. The frame is then decoded again
        // with the other version: cheaper than a second request to learn the shape of the body.
        if ($apiKey === Generated\ApiKey::ApiVersions && $request->requestVersion !== $request->responseVersion) {
            $versions[] = $request->responseVersion;
        }

        $last = array_key_last($versions);

        foreach ($versions as $index => $version) {
            try {
                // A response header of v1 and above ends with tagged fields, which the client does not use.
                // ApiVersions always has a header of v0: responseHeaderVersion() knows it.
                if ($apiKey->responseHeaderVersion($version) >= 1) {
                    $reader->readTaggedFields();
                }

                /** @var Generated\Response */
                $response = $request->request->responseType()::decode($reader, $version);
                $throttleMs = property_exists($response, 'throttleTimeMs') ? $response->throttleTimeMs : 0;

                if (\is_int($throttleMs) && $throttleMs > 0 && shouldThrottle($apiKey, $version)) {
                    $this->throttledUntilNs = max($this->throttledUntilNs ?? 0, nowNs() + $throttleMs * 1_000_000);
                }

                $request->deferred->complete($response);

                return;
            } catch (Exception $exception) {
                if (!$exception instanceof MalformedResponse || $index === $last) {
                    $request->deferred->fail($exception);

                    return;
                }

                // Skip the length and correlation id again.
                $reader->reset(8);
            }
        }
    }

    /**
     * @param positive-int $correlationId
     * @param non-negative-int $version
     * @param Generated\Request<*> $request
     */
    private function frame(Generated\Request $request, int $correlationId, int $version): string
    {
        $apiKey = $request->apiKey();
        $payload = new Writer();
        $payload->writeInt32(0);

        new Generated\RequestHeader(
            requestApiKey: $apiKey->value,
            requestApiVersion: $version,
            correlationId: $correlationId,
            clientId: $this->config->clientId,
        )->encode($payload, $apiKey->requestHeaderVersion($version));

        $request->encode($payload, $version);

        // Drop the writer's reference before filling in the length so PHP can update the string in place.
        $frame = (string) $payload;
        unset($payload);
        $length = pack('N', \strlen($frame) - 4);

        for ($i = 0; $i < 4; ++$i) {
            $frame[$i] = $length[$i];
        }

        return $frame;
    }

    /**
     * @return positive-int
     */
    private function nextCorrelationId(): int
    {
        if ($this->correlationId === self::MAX_CORRELATION_ID) {
            $this->correlationId = 0;
        }

        return ++$this->correlationId;
    }

    /**
     * Closes the connection once. Every waiting request and every onClose callback gets the reason at once,
     * so nobody uses a dead connection.
     */
    private function shutdown(Exception $reason): void
    {
        if ($this->closed !== null) {
            return;
        }

        $this->closed = $reason;
        $this->shutdownSignal?->complete(null);
        $this->socket->close();

        $requests = $this->pending;
        $this->pending = [];

        foreach ($requests as $request) {
            $request->deferred->fail($reason);
        }

        $callbacks = $this->onClose;
        $this->onClose = [];

        foreach ($callbacks as $callback) {
            $callback($reason);
        }
    }

    private function failure(IoException|Exception $exception): Exception
    {
        return $exception instanceof Exception
            ? $exception
            : new ConnectionClosed("Connection failed: {$this->endpoint}: {$exception->getMessage()}");
    }
}
