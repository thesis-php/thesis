<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\Server\Config\TcpEndpoint;
use Thesis\Http\Server\Config\UnixEndpoint;
use Thesis\Net\InetAddress;
use function Thesis\Http\thrown;
use function Thesis\Time\sec;

#[Test]
#[Covers(Config::class)]
final class ConfigTest
{
    public function usesTheDefaultRequestLimitsAndTimeouts(): void
    {
        $config = new Config(0);

        Assert::same($config->maxConnections, 1024);
        Assert::null($config->maxRequestsPerConnection);
        Assert::same($config->maxHeadBytes, 65_536);
        Assert::same($config->maxBodyBytes, 16_777_216);
        Assert::same($config->maxCodingLayers, 4);
        Assert::null($config->minBodyBytesPerSecond);
        Assert::equals($config->headTimeout, sec(10));
        Assert::equals($config->idleTimeout, sec(30));
        Assert::equals($config->bodyIdleTimeout, sec(30));
        Assert::equals($config->writeTimeout, sec(30));
        Assert::equals($config->tlsHandshakeTimeout, sec(10));
        Assert::equals($config->shutdownTimeout, sec(5));
    }

    public function expandsAddressesUsingTransportDefaults(): void
    {
        $address = new InetAddress('127.0.0.1', 0);

        $tcp = new Config($address);
        $unix = new Config('/test.sock');

        Assert::equals($tcp->endpoint, new TcpEndpoint($address, backlog: 511, reusePort: false, noDelay: true));
        Assert::equals($unix->endpoint, new UnixEndpoint('/test.sock', backlog: 511));
    }

    public function expandsPortToAnIpv4LoopbackEndpoint(): void
    {
        $config = new Config(8080);

        Assert::equals($config->endpoint, new TcpEndpoint(new InetAddress('127.0.0.1', 8080)));
    }

    public function requiresAtLeastOneEndpoint(): void
    {
        Expect::exception(\ValueError::class);
        new Config(endpoints: []);
    }

    public function validatesEachConfiguredTimeout(): void
    {
        $negative = sec(-1);

        foreach ([
            'headTimeout' => static fn() => new Config(0, headTimeout: $negative),
            'idleTimeout' => static fn() => new Config(0, idleTimeout: $negative),
            'bodyIdleTimeout' => static fn() => new Config(0, bodyIdleTimeout: $negative),
            'writeTimeout' => static fn() => new Config(0, writeTimeout: $negative),
            'tlsHandshakeTimeout' => static fn() => new Config(0, tlsHandshakeTimeout: $negative),
            'shutdownTimeout' => static fn() => new Config(0, shutdownTimeout: $negative),
        ] as $name => $configure) {
            $error = thrown($configure);
            Assert::instanceOf($error, \ValueError::class);
            Assert::same($error->getMessage(), "The {$name} option must be a non-negative duration.");
        }
    }

    public function rejectsBothEndpointOptions(): void
    {
        Expect::exception(\ValueError::class);
        new Config(8080, endpoints: [new UnixEndpoint('/test.sock')]);
    }

    public function rejectsRelativeSocketPathStrings(): void
    {
        Expect::exception(\ValueError::class);

        new Config('app.sock');
    }

    public function keepsExplicitEndpointsAndHttpLimits(): void
    {
        $tcp = new TcpEndpoint(new InetAddress('127.0.0.1', 0), backlog: 32, reusePort: true, noDelay: false);
        $unix = new UnixEndpoint('test.sock', backlog: 16);

        $tcpConfig = new Config($tcp, maxConnections: 8);
        $unixConfig = new Config($unix, maxRequestsPerConnection: 2);

        Assert::same($tcpConfig->endpoint, $tcp);
        Assert::same($tcpConfig->maxConnections, 8);
        Assert::same($unixConfig->endpoint, $unix);
        Assert::same($unixConfig->maxRequestsPerConnection, 2);
    }
}
