<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Internal;

use Thesis\Kafka\SASL\Authenticator;
use Thesis\Kafka\SASL\Session;

/**
 * The SCRAM mechanisms of RFC 5802 (SCRAM-SHA-256 and SCRAM-SHA-512).
 *
 * @internal
 */
abstract readonly class ScramAuthenticator implements Authenticator
{
    private const int DEFAULT_MIN_ITERATIONS = 4096;
    private const int DEFAULT_NONCE_LENGTH = 20;

    /**
     * @param non-empty-string $username
     * @param non-empty-string $password
     * @param string $zid the authorization identity, or empty to act as $username
     * @param ?string $nonce a fixed client nonce for tests, or null for a random one
     * @param bool $isToken whether $username and $password are a delegation token (KIP-48): adds `tokenauth=true`
     * @param int<4096, max> $minIterations the fewest iterations the server may ask for, RFC 5802 recommends 4096
     * @param int<20, max> $nonceLength the length of a random nonce in bytes
     */
    final public function __construct(
        private string $username,
        private string $password,
        private string $zid = '',
        private ?string $nonce = null,
        private bool $isToken = false,
        private int $minIterations = self::DEFAULT_MIN_ITERATIONS,
        private int $nonceLength = self::DEFAULT_NONCE_LENGTH,
    ) {}

    abstract protected function algorithm(): HashAlgorithm;

    final public function mechanism(): string
    {
        return match ($this->algorithm()) {
            HashAlgorithm::Sha256 => 'SCRAM-SHA-256',
            HashAlgorithm::Sha512 => 'SCRAM-SHA-512',
        };
    }

    final public function authenticate(): Session
    {
        /** @var non-empty-string */
        $nonce = base64_encode($this->nonce ?? random_bytes($this->nonceLength));

        // SCRAM separates attributes with "," and "=", so the username escapes them.
        $user = strtr($this->username, ['=' => '=3D', ',' => '=2C']);

        // The server signs client-first-message-bare, the first message without the GS2 header, as it is.
        $clientFirstBare = "n={$user},r={$nonce}";

        if ($this->isToken) {
            $clientFirstBare .= ',tokenauth=true';
        }

        // The GS2 header: no channel binding and the authorization identity, if any.
        $gs2Header = 'n,';

        if ($this->zid !== '') {
            $gs2Header .= 'a=' . strtr($this->zid, ['=' => '=3D', ',' => '=2C']);
        }

        $gs2Header .= ',';

        return new ScramSession(
            algorithm: $this->algorithm(),
            password: $this->password,
            clientNonce: $nonce,
            clientFirstBare: $clientFirstBare,
            clientFirstMessage: $gs2Header . $clientFirstBare,
            minIterations: $this->minIterations,
        );
    }
}
