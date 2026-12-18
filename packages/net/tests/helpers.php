<?php

declare(strict_types=1);

namespace Thesis\Net;

use Testo\Assert;
use Thesis\Async\Group;
use Thesis\Io\UnexpectedEof;
use function Thesis\Async\async;

/**
 * A self-signed certificate that is its own CA, valid for $name, localhost and both loopback IP addresses.
 * Pass the returned certificate's $certFile as the CA file for the TLS peer that verifies the certificate.
 * Generated once per process.
 *
 * @param non-empty-string $name
 */
function certificate(string $name): Certificate
{
    /** @var array<string, Certificate> $certificates */
    static $certificates = [];

    if (isset($certificates[$name])) {
        return $certificates[$name];
    }

    $dir = sys_get_temp_dir() . '/thesis-net-' . getmypid();

    if (!is_dir($dir)) {
        mkdir($dir);
        register_shutdown_function(static function () use ($dir) {
            $files = glob($dir . '/*');
            array_map(unlink(...), $files === false ? [] : $files);
            rmdir($dir);
        });
    }

    $config = "{$dir}/{$name}.cnf";
    file_put_contents(
        filename: $config,
        data: "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nbasicConstraints = CA:TRUE\n"
        . "subjectAltName = DNS:{$name}, DNS:localhost, IP:127.0.0.1, IP:::1\n",
    );
    $options = [
        'config' => $config,
        'digest_alg' => 'sha256',
        'x509_extensions' => 'ext',
    ];
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    \assert($key instanceof \OpenSSLAsymmetricKey);
    // openssl_csr_new() takes the key by reference
    $request = openssl_csr_new(['commonName' => $name], $key, $options);
    \assert($key instanceof \OpenSSLAsymmetricKey);
    \assert($request instanceof \OpenSSLCertificateSigningRequest);
    $certificate = openssl_csr_sign(
        csr: $request,
        ca_certificate: null,
        private_key: $key,
        days: 1,
        options: $options,
        serial: random_int(1, PHP_INT_MAX),
    );
    \assert($certificate !== false);
    openssl_x509_export_to_file($certificate, "{$dir}/{$name}.crt");
    openssl_pkey_export_to_file($key, "{$dir}/{$name}.key");

    return $certificates[$name] = new Certificate(certFile: "{$dir}/{$name}.crt", keyFile: "{$dir}/{$name}.key");
}

/**
 * Two ends of a TCP connection over loopback: the client one first.
 *
 * @param non-empty-string $host
 * @return array{Socket, Socket}
 */
function tcpPair(string $host = '127.0.0.1'): array
{
    $server = SocketListener::listen($host, 0);

    try {
        return async(static function (Group $group) use ($server) {
            \assert($server->address instanceof InetAddress);
            $accepted = $group->task($server->accept(...));
            $client = Socket::connect($server->address->ip, $server->address->port);
            $accepted = $accepted->await();
            \assert($accepted !== null);

            return [$client, $accepted];
        });
    } finally {
        $server->close();
    }
}

/**
 * Whether Nagle's algorithm is off for $socket, which the API does not show.
 */
function noDelay(Socket $socket): bool
{
    return socket_get_option(rawSocket($socket), SOL_TCP, TCP_NODELAY) !== 0;
}

function rawSocket(Socket $socket): \Socket
{
    $stream = \Closure::bind(static fn() => $socket->stream, null, Socket::class)();
    \assert(\is_resource($stream));
    $raw = socket_import_stream($stream);
    \assert($raw !== false);

    return $raw;
}

/**
 * @param positive-int $length
 */
function readExactly(Socket $socket, int $length): string
{
    $bytes = '';

    while (($missing = $length - \strlen($bytes)) > 0) {
        $bytes .= $socket->read($missing) ?? throw new UnexpectedEof();
    }

    return $bytes;
}

/**
 * Sends $up from the client to the server and $down back, all at once.
 *
 * @return array{string, string} what the server and the client have received
 */
function exchange(Socket $client, Socket $server, string $up, string $down): array
{
    return async(static function (Group $group) use ($client, $server, $up, $down) {
        $group->task(static fn() => $client->write($up));
        $group->task(static fn() => $server->write($down));
        $receivedUp = $group->task(static fn() => $up === '' ? '' : readExactly($server, \strlen($up)));
        $receivedDown = $group->task(static fn() => $down === '' ? '' : readExactly($client, \strlen($down)));

        return [$receivedUp->await(), $receivedDown->await()];
    });
}

/**
 * What $fn throws, for a test that goes on after the failure.
 * When the exception is the only outcome, use Expect::exception() instead.
 *
 * @param callable(): mixed $fn
 */
function thrown(callable $fn): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $exception) {
        return $exception;
    }

    Assert::fail('Nothing was thrown.');
}
