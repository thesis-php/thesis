<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Composer\InstalledVersions;
use Thesis\Net\ClientTls;
use Time\Duration;
use function Thesis\Time\sec;

/**
 * @api
 */
final readonly class Config
{
    /**
     * @var non-empty-list<Config\Endpoint>
     */
    public array $seeds;

    public Duration $connectTimeout;

    public Duration $requestTimeout;

    public Duration $metadataMaxAge;

    /**
     * @var non-empty-string
     */
    public string $clientSoftwareVersion;

    /**
     * @param non-empty-list<Config\Endpoint|non-empty-string> $seeds the brokers to ask for the cluster first,
     *     each as `host:port`
     * @param non-empty-string $clientId
     * @param ?Duration $connectTimeout the time limit of a TCP connection with its TLS handshake, 5 s if null
     * @param ?Duration $requestTimeout the time limit of a request with its retries, 30 s if null
     * @param non-empty-string $clientSoftwareName
     * @param ?non-empty-string $clientSoftwareVersion the installed version of thesis/kafka if null
     * @param ?ClientTls $tls connects over TLS if set
     * @param list<non-empty-string> $preloadTopics topics whose metadata is loaded with every metadata request
     * @param ?Duration $metadataMaxAge the interval between metadata refreshes, 5 min if null
     * @throws Exception\InvalidConfiguration if a seed address lacks a host or a valid port
     */
    public function __construct(
        array $seeds,
        public string $clientId = 'thesis',
        ?Duration $connectTimeout = null,
        ?Duration $requestTimeout = null,
        public string $clientSoftwareName = 'thesis',
        ?string $clientSoftwareVersion = null,
        public ?ClientTls $tls = null,
        public ?Config\SASLConfig $sasl = null,
        public array $preloadTopics = [],
        ?Duration $metadataMaxAge = null,
    ) {
        $this->seeds = array_map(Config\Endpoint::parse(...), $seeds);
        $this->connectTimeout = $connectTimeout ?? sec(5);
        $this->requestTimeout = $requestTimeout ?? sec(30);
        $this->metadataMaxAge = $metadataMaxAge ?? sec(5 * 60);
        $this->clientSoftwareVersion = $clientSoftwareVersion ?? self::installedVersion();
    }

    /**
     * @return non-empty-string
     */
    private static function installedVersion(): string
    {
        $version = InstalledVersions::isInstalled('thesis/kafka')
            ? InstalledVersions::getPrettyVersion('thesis/kafka')
            : null;

        return $version === null || $version === '' ? 'dev' : $version;
    }
}
