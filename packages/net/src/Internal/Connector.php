<?php

declare(strict_types=1);

namespace Thesis\Net\Internal;

use Thesis\Async\Cancelled;
use Thesis\Async\StreamWatcher;
use Thesis\Async\TaskCancelled;
use Thesis\Net\ConnectFailed;
use Thesis\Net\Socket;
use Time\TimeException;

/**
 * @internal
 * @phpstan-import-type AddressLookup from TcpRace
 */
final readonly class Connector
{
    /**
     * @param non-empty-list<non-empty-string>|AddressLookup $source
     * @param int<0, 65535> $port
     * @param non-empty-string $host what the caller asked for, for the messages and the TLS peer name
     * @throws ConnectFailed if no address accepts the connection
     * @throws TimeException if a DNS deadline exceeds the range of the loop clock
     * @throws TaskCancelled if the group cancels the connection task
     * @throws Cancelled if cancellation interrupts the wait
     */
    public static function tcp(array|\Closure $source, int $port, bool $noDelay, string $host): Socket
    {
        $context = ['socket' => ['tcp_nodelay' => $noDelay]];
        $attempt = static fn(string $ip) => self::attempt(
            scheme: 'tcp',
            address: str_contains($ip, ':') ? "[{$ip}]:{$port}" : "{$ip}:{$port}",
            context: $context,
            host: $host,
        );
        $outcome = \is_array($source) && \count($source) === 1
            ? $attempt($source[0])
            : TcpRace::connect($source, $attempt);

        if ($outcome instanceof Socket) {
            return $outcome;
        }

        $endpoint = str_contains($host, ':') ? "[{$host}]:{$port}" : "{$host}:{$port}";

        throw new ConnectFailed("Failed to connect to {$endpoint}: {$outcome}");
    }

    /**
     * @param non-empty-string $path
     * @throws ConnectFailed if the Unix socket does not accept the connection
     * @throws Cancelled if cancellation interrupts the wait
     */
    public static function unix(string $path): Socket
    {
        $outcome = self::attempt(scheme: 'unix', address: $path, context: [], host: null);

        if ($outcome instanceof Socket) {
            return $outcome;
        }

        throw new ConnectFailed(\sprintf('Failed to connect to unix:%s: %s', $path, $outcome));
    }

    /**
     * @param 'tcp'|'unix' $scheme
     * @param non-empty-string $address
     * @param array<string, array<string, mixed>> $context
     * @param ?non-empty-string $host
     * @return Socket|non-empty-string the connected socket, or an error message if the connection failed
     */
    private static function attempt(string $scheme, string $address, array $context, ?string $host): Socket|string
    {
        // PHP leaves the message empty only for a failure it cannot name ("Unknown error"), and no test can cause one.
        // @infection-ignore FunctionCallRemoval
        error_clear_last();
        // A context of its own: enableTls() sets options on it, and the default context is shared by every stream.
        $stream = @stream_socket_client(
            address: "{$scheme}://{$address}",
            error_code: $errno,
            error_message: $error,
            timeout: null,
            flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            context: stream_context_create($context),
        );

        if ($stream === false) {
            // the message of PHP, see above
            // @infection-ignore LogicalAnd
            return \sprintf(
                '%s: %s',
                $address,
                \is_string($error) && $error !== '' ? $error : lastError('Connection failed'),
            );
        }

        $unixPeerPath = null;

        if ($scheme === 'unix') {
            // The working directory may change during the wait.
            $unixPeerPath = $address;

            if (!str_starts_with($address, '/')) {
                $cwd = @getcwd();
                $unixPeerPath = $cwd === false ? null : $cwd . '/' . $address;
            }
        }

        try {
            new StreamWatcher($stream)->awaitWritable();
        } catch (\Throwable $exception) {
            fclose($stream);

            throw $exception;
        }

        if (stream_socket_get_name($stream, true) === false) {
            $reason = self::socketError($stream);
            fclose($stream);

            return \sprintf('%s: %s', $address, $reason);
        }

        return $scheme === 'unix'
            ? Socket::fromUnixStream($stream, $unixPeerPath)
            : Socket::fromTcpStream($stream, $host);
    }

    /**
     * @param resource $stream
     * @return non-empty-string
     */
    private static function socketError(mixed $stream): string
    {
        if (\function_exists('socket_import_stream')) {
            $socket = @socket_import_stream($stream);
            // A TCP stream is imported and its option is read, and a failed connect has an error:
            // the checks only narrow the types for PHPStan.
            // @infection-ignore DecrementInteger, IncrementInteger
            $errno = $socket === false ? 0 : @socket_get_option($socket, SOL_SOCKET, SO_ERROR);

            // see above
            // @infection-ignore DecrementInteger, LogicalAnd
            $reason = \is_int($errno) && $errno !== 0 ? socket_strerror($errno) : '';

            if ($reason !== '') {
                return $reason;
            }
        }

        return 'Connection refused or the host is unreachable';
    }
}
