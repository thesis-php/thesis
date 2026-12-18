<?php

declare(strict_types=1);

namespace Thesis\Net\HostResolver;

use Thesis\Async\KeyedMutex;
use Thesis\Async\StreamWatcher;
use Thesis\Io\Buffer;
use Thesis\Io\IoException;
use Thesis\Net\DnsFailed;
use Thesis\Net\HostResolver;
use Thesis\Net\InetAddress;
use Thesis\Net\Internal\Connector;
use Thesis\Net\Internal\Dns\Cached;
use Thesis\Net\Internal\Dns\Message;
use Thesis\Net\Internal\Dns\Response;
use Thesis\Net\Internal\Dns\SystemConfig;
use Thesis\Net\Socket;
use Time\Duration;
use function Thesis\Async\all;
use function Thesis\Async\now;
use function Thesis\Async\timeoutOr;
use function Thesis\Net\Internal\asciiHost;
use function Thesis\Net\Internal\lastError;
use function Thesis\Time\sec;
use function Thesis\Time\toNs;

/**
 * This stub resolver follows glibc's lookup order without blocking the event loop. It checks /etc/hosts first,
 * then sends A and AAAA queries
 * to the name servers, over UDP and over TCP if the answer does not fit. Answers are cached for their TTL.
 *
 * @api
 */
final class Dns implements HostResolver
{
    private const int MAX_CACHED = 1024;

    /**
     * A day, as most resolvers cap it: a record with a huge TTL must not stay in a long-running process for good.
     * In seconds, as the TTLs on the wire.
     */
    private const int MAX_TTL = 24 * 60 * 60;

    /**
     * The resolver configured by /etc/resolv.conf and /etc/hosts, read once.
     */
    public static function system(): self
    {
        static $resolver = self::fromFiles();

        /** @var self */
        return $resolver;
    }

    /**
     * A resolver configured by files in the formats of /etc/resolv.conf and /etc/hosts.
     * Only what affects host names is taken: nameserver, search, domain and the options ndots, timeout, attempts.
     * A missing file is as if empty: with no nameserver, 127.0.0.1 is asked.
     */
    public static function fromFiles(string $resolvConf = '/etc/resolv.conf', string $hosts = '/etc/hosts'): self
    {
        $config = SystemConfig::load($resolvConf, $hosts);

        return new self(
            nameservers: $config->nameservers,
            hosts: $config->hosts,
            search: $config->search,
            ndots: $config->ndots,
            timeout: sec($config->timeout),
            attempts: $config->attempts,
        );
    }

    /**
     * @var array<non-empty-string, Cached>
     */
    private array $cache = [];

    private readonly KeyedMutex $lookups;

    private readonly Duration $timeout;

    /**
     * @param non-empty-list<InetAddress> $nameservers asked in this order, the next one if a server fails or is silent
     * @param array<non-empty-string, non-empty-list<non-empty-string>> $hosts lower-case host name => its addresses,
     *     as in /etc/hosts
     * @param list<non-empty-string> $search domains appended to a name with fewer than $ndots dots
     * @param non-negative-int $ndots
     * @param ?Duration $timeout how long to wait for one server to answer, 5 seconds if null
     * @param positive-int $attempts rounds over the servers
     */
    public function __construct(
        private readonly array $nameservers,
        private readonly array $hosts = [],
        private readonly array $search = [],
        private readonly int $ndots = 1,
        ?Duration $timeout = null,
        private readonly int $attempts = 2,
    ) {
        $this->lookups = new KeyedMutex();

        // A default value cannot call a function or a static method.
        // A test of the default would wait for seconds.
        // @infection-ignore DecrementInteger, IncrementInteger
        $this->timeout = $timeout ?? sec(5);
    }

    /**
     * The resolver returns IPv6 addresses first. {@see Socket::connect()} alternates families, starting with IPv6.
     * An internationalized name is asked for in its ASCII form (UTS #46), which needs ext-intl.
     *
     * @param ?callable(non-empty-list<non-empty-string>): void $onAddresses receives positive DNS answers
     *     as each family arrives. Local and cached addresses are returned directly. A callback failure propagates.
     * @param-immediately-invoked-callable $onAddresses
     */
    public function resolve(string $host, ?callable $onAddresses = null): array
    {
        $name = asciiHost($host) ?? throw new DnsFailed(\sprintf('"%s" is not a valid host name.', $host));
        $absolute = str_ends_with($name, '.');
        $name = rtrim($name, '.');

        if ($name === '') {
            throw new DnsFailed(\sprintf('"%s" is not a valid host name.', $host));
        }

        if (filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return [$name];
        }

        if (isset($this->hosts[$name])) {
            return $this->hosts[$name];
        }

        // RFC 6761: localhost is loopback, whatever the name servers say.
        if ($name === 'localhost' || str_ends_with($name, '.localhost')) {
            return ['::1', '127.0.0.1'];
        }

        // An absolute name skips the search domains: its answer may differ from that of the name without the dot.
        // Swapping the two private key formats keeps the two entries distinct.
        // @infection-ignore Ternary
        $cacheKey = $absolute ? "{$name}." : $name;
        $addresses = $this->cachedAddresses($cacheKey);

        if ($addresses !== null) {
            return $addresses;
        }

        return $this->lookups->synchronized(
            key: $cacheKey,
            fn: fn() => $this->cachedAddresses($cacheKey) ?? $this->lookup(
                host: $host,
                name: $name,
                absolute: $absolute,
                cacheKey: $cacheKey,
                onAddresses: $onAddresses,
            ),
        );
    }

    /**
     * @param non-empty-string $key
     * @return ?non-empty-list<non-empty-string>
     */
    private function cachedAddresses(string $key): ?array
    {
        $cached = $this->cache[$key] ?? null;

        return $cached !== null && $cached->expiresAt > toNs(now()) ? $cached->addresses : null;
    }

    /**
     * @param non-empty-string $host
     * @param non-empty-string $name
     * @param non-empty-string $cacheKey
     * @param ?callable(non-empty-list<non-empty-string>): void $onAddresses
     * @return non-empty-list<non-empty-string>
     * @throws DnsFailed
     */
    private function lookup(
        string $host,
        string $name,
        bool $absolute,
        string $cacheKey,
        ?callable $onAddresses,
    ): array {
        $errors = [];

        foreach ($this->candidates($name, $absolute) as $candidate) {
            $queries = [];

            foreach ([Message::AAAA, Message::A] as $type) {
                $queries[] = function () use ($candidate, $type, $onAddresses) {
                    try {
                        $answer = $this->query($candidate, $type);
                    } catch (DnsFailed $error) {
                        return $error;
                    }

                    if ($onAddresses !== null && $answer[0]->addresses !== []) {
                        $onAddresses($answer[0]->addresses);
                    }

                    return $answer;
                };
            }

            $addresses = [];
            $expiresAt = null;
            $complete = true;

            foreach (all($queries) as $answer) {
                if ($answer instanceof DnsFailed) {
                    $complete = false;
                    $errors[] = $answer->getMessage();

                    continue;
                }

                [$response, $expiry] = $answer;

                if ($response->addresses !== []) {
                    $addresses = [...$addresses, ...$response->addresses];
                    $expiresAt = $expiresAt === null ? $expiry : min($expiresAt, $expiry);
                }
            }

            if ($addresses !== []) {
                if ($complete && $expiresAt > toNs(now())) {
                    $this->store($cacheKey, $addresses, $expiresAt);
                }

                return $addresses;
            }

        }

        throw new DnsFailed(
            $errors === []
                ? \sprintf('Host "%s" not found.', $host)
                : \sprintf('Failed to resolve "%s": ', $host) . implode('; ', array_unique($errors)),
        );
    }

    /**
     * The names to ask for, in order, as glibc derives them from $search and $ndots.
     *
     * @param non-empty-string $name
     * @return non-empty-list<non-empty-string>
     */
    private function candidates(string $name, bool $absolute): array
    {
        if ($absolute || $this->search === []) {
            return [$name];
        }

        $searched = array_map(static fn(string $domain) => "{$name}.{$domain}", $this->search);

        return substr_count($name, '.') >= $this->ndots ? [$name, ...$searched] : [...$searched, $name];
    }

    /**
     * @param non-empty-string $name
     * @param Message::A|Message::AAAA $type
     * @return array{Response, int} the answer and its expiry in nanoseconds on the loop clock
     * @throws DnsFailed if no server has answered
     */
    private function query(string $name, int $type): array
    {
        $errors = [];

        for ($attempt = 0; $attempt < $this->attempts; ++$attempt) {
            foreach ($this->nameservers as $nameserver) {
                // A test would draw ids for a long time to see a bound.
                // @infection-ignore DecrementInteger, IncrementInteger
                $request = Message::query(random_int(0, 0xFFFF), $name, $type);

                try {
                    $response = timeoutOr($this->timeout, static fn() => self::udp($nameserver, $request));

                    if ($response?->isTruncated === true) {
                        $response = timeoutOr($this->timeout, static fn() => self::tcp($nameserver, $request));
                    }
                } catch (IoException $exception) {
                    $errors[] = "{$nameserver}: {$exception->getMessage()}";

                    continue;
                }

                if ($response === null) {
                    $errors[] = "{$nameserver}: timed out";
                } elseif ($response->rcode === Message::NOERROR || $response->rcode === Message::NXDOMAIN) {
                    $ttl = sec(min($response->ttl, self::MAX_TTL));

                    return [$response, toNs(now()->add($ttl))];
                } else {
                    $errors[] = $nameserver . ': ' . self::rcodeName($response->rcode);
                }
            }
        }

        throw new DnsFailed("{$name}: " . implode('; ', array_unique($errors)));
    }

    /**
     * @throws IoException
     */
    private static function udp(InetAddress $nameserver, string $request): Response
    {
        // PHP leaves the message empty only for a failure it cannot name ("Unknown error"), and no test can cause one.
        // @infection-ignore FunctionCallRemoval
        error_clear_last();
        // A socket per query: a random source port, along with a random id, protects from spoofed answers.
        $stream = @stream_socket_client(
            address: 'udp://' . $nameserver,
            error_code: $errno,
            error_message: $error,
            timeout: null,
            flags: STREAM_CLIENT_CONNECT,
            context: stream_context_create(),
        );

        if ($stream === false) {
            throw new DnsFailed(
                \is_string($error) && $error !== '' ? $error : lastError('Failed to create a UDP socket.'),
            );
        }

        try {
            stream_set_blocking($stream, false);
            // A read takes a whole datagram. Level reads would only add PHP's buffer scan to polling.
            // @infection-ignore TrueValue
            $watcher = new StreamWatcher($stream, unbuffered: true);
            // A failed fwrite() of a socket reports its own warning, which replaces the last error.
            // @infection-ignore FunctionCallRemoval
            error_clear_last();

            if (@fwrite($stream, $request) !== \strlen($request)) {
                throw new DnsFailed(lastError('Failed to send the query.'));
            }

            while (true) {
                // Only a read after a wait could take an error of another fiber, and a refusal comes
                // at the first read: on loopback the OS has it before fwrite() returns.
                // @infection-ignore FunctionCallRemoval
                error_clear_last();
                // A UDP datagram holds at most 65 507 bytes over IPv4, 65 527 over IPv6: a longer read takes it whole.
                // @infection-ignore DecrementInteger, IncrementInteger
                $bytes = @fread($stream, 65_535);

                if ($bytes === false) {
                    throw new DnsFailed(lastError('Connection refused'));
                }

                if ($bytes === '') {
                    $watcher->awaitReadable();

                    continue;
                }

                // A late answer to an earlier query of the same socket cannot happen, but a stray datagram can.
                $response = Message::parse($bytes, $request);

                if ($response !== null) {
                    return $response;
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * @throws IoException
     */
    private static function tcp(InetAddress $nameserver, string $request): Response
    {
        // The query is one write: Nagle's algorithm has nothing to hold back.
        // @infection-ignore TrueValue
        $socket = Connector::tcp([$nameserver->ip], $nameserver->port, noDelay: true, host: $nameserver->ip);

        try {
            $socket->write(pack('n', \strlen($request)) . $request);
            $buffer = new Buffer();
            // fill() buffers at least so many bytes, and the message follows its length anyway.
            // @infection-ignore IncrementInteger
            $buffer->fill($socket, 2);
            $length = $buffer->readUint16();
            $buffer->fill($socket, $length);
            $response = Message::parse($buffer->read($length), $request);
        } finally {
            $socket->close();
        }

        return $response ?? throw new DnsFailed('The answer is to another query.');
    }

    /**
     * @param int<0, 15> $rcode
     */
    private static function rcodeName(int $rcode): string
    {
        return match ($rcode) {
            1 => 'format error',
            2 => 'server failure',
            4 => 'not implemented',
            5 => 'refused',
            default => \sprintf('response code %d', $rcode),
        };
    }

    /**
     * @param non-empty-string $key the name, with a trailing dot if it was asked for as absolute
     * @param non-empty-list<non-empty-string> $addresses
     */
    private function store(string $key, array $addresses, int $expiresAt): void
    {
        unset($this->cache[$key]);

        if (\count($this->cache) >= self::MAX_CACHED) {
            unset($this->cache[array_key_first($this->cache)]);
        }

        $this->cache[$key] = new Cached(addresses: $addresses, expiresAt: $expiresAt);
    }
}
