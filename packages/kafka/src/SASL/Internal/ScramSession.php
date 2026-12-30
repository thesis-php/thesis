<?php

declare(strict_types=1);

namespace Thesis\Kafka\SASL\Internal;

use Thesis\Kafka\Exception\SaslAuthenticationFailed;
use Thesis\Kafka\SASL;

/**
 * @internal
 */
final class ScramSession implements SASL\Session
{
    /**
     * The signature the server must send in server-final-message, empty until step 1.
     */
    private string $expectedServerSignature = '';

    /**
     * @param non-empty-string $password
     * @param non-empty-string $clientNonce
     * @param non-empty-string $clientFirstBare
     * @param non-empty-string $clientFirstMessage
     * @param positive-int $minIterations
     */
    public function __construct(
        private readonly HashAlgorithm $algorithm,
        private readonly string $password,
        private readonly string $clientNonce,
        private readonly string $clientFirstBare,
        private readonly string $clientFirstMessage,
        private readonly int $minIterations,
    ) {}

    public function start(): SASL\Exchange
    {
        // The broker replies to client-first-message with server-first-message: the combined nonce, the salt
        // and the iteration count, which challenge() processes.
        return SASL\Exchange::continue($this->clientFirstMessage);
    }

    public function challenge(int $step, string $bytes): SASL\Exchange
    {
        return match ($step) {
            1 => $this->processServerFirst($bytes),
            2 => $this->processServerFinal($bytes),
            default => throw new SaslAuthenticationFailed(
                "The SCRAM exchange ends at step 2, got step {$step}.",
            ),
        };
    }

    /**
     * Answers server-first-message: `r=<combined nonce>,s=<base64 salt>,i=<iterations>[,extensions]`.
     *
     * @throws SaslAuthenticationFailed
     */
    private function processServerFirst(string $serverFirst): SASL\Exchange
    {
        $attributes = self::parseAttributes($serverFirst);

        $combinedNonce = $attributes['r'] ?? throw new SaslAuthenticationFailed(
            'SCRAM server-first-message has no nonce (r=).',
        );

        // The server appends its nonce to the client's. Another prefix means another session or an attacker:
        // stop before deriving any keys.
        if (!str_starts_with($combinedNonce, $this->clientNonce)) {
            throw new SaslAuthenticationFailed(
                'The SCRAM server nonce does not start with the client nonce: a possible replay attack.',
            );
        }

        $encodedSalt = $attributes['s'] ?? throw new SaslAuthenticationFailed(
            'SCRAM server-first-message has no salt (s=).',
        );

        $salt = base64_decode($encodedSalt, strict: true);

        if ($salt === false) {
            throw new SaslAuthenticationFailed('The SCRAM server salt is not valid base64.');
        }

        $iterationCount = $attributes['i'] ?? throw new SaslAuthenticationFailed(
            'SCRAM server-first-message has no iteration count (i=).',
        );

        // ctype_digit() accepts only digits: (int) would take "12abc" for 12.
        if (!ctype_digit($iterationCount)) {
            throw new SaslAuthenticationFailed(
                message: "The SCRAM iteration count is not a non-negative integer: {$iterationCount}.",
            );
        }

        $iterations = (int) $iterationCount;

        if ($iterations < $this->minIterations) {
            throw new SaslAuthenticationFailed(
                "The SCRAM iteration count {$iterations} is below the minimum {$this->minIterations}.",
            );
        }

        $password = hash_pbkdf2(
            $this->algorithm->value,
            $this->password,
            $salt,
            $iterations,
            binary: true,
        );

        $clientKey = hash_hmac($this->algorithm->value, 'Client Key', $password, true);
        $storedKey = hash($this->algorithm->value, $clientKey, true);

        $clientFinalWithoutProof = "c=biws,r={$combinedNonce}";

        // Both sides sign authMessage: the server builds the same string to verify the proof of the client.
        $authMessage = "{$this->clientFirstBare},{$serverFirst},{$clientFinalWithoutProof}";

        $clientSignature = hash_hmac($this->algorithm->value, $authMessage, $storedKey, true);
        $clientProof = $clientKey ^ $clientSignature;

        $serverKey = hash_hmac($this->algorithm->value, 'Server Key', $password, true);
        $this->expectedServerSignature = base64_encode(
            hash_hmac($this->algorithm->value, $authMessage, $serverKey, true),
        );

        $clientFinal = $clientFinalWithoutProof . ',p=' . base64_encode($clientProof);

        return SASL\Exchange::continue($clientFinal);
    }

    /**
     * Checks server-final-message: `v=<base64 server signature>` on success, `e=<error>` on a failure.
     *
     * @throws SaslAuthenticationFailed
     */
    private function processServerFinal(string $serverFinal): SASL\Exchange
    {
        $attributes = self::parseAttributes($serverFinal);

        if (isset($attributes['e'])) {
            throw new SaslAuthenticationFailed("The SCRAM server rejected the authentication: {$attributes['e']}.");
        }

        $signature = $attributes['v'] ?? throw new SaslAuthenticationFailed(
            'SCRAM server-final-message has no server signature (v=).',
        );

        if (!hash_equals($this->expectedServerSignature, $signature)) {
            throw new SaslAuthenticationFailed(
                'The SCRAM server signature does not match: the broker has not proved that it knows the password.',
            );
        }

        return SASL\Exchange::done();
    }

    /**
     * @return array<string, string>
     */
    private static function parseAttributes(string $message): array
    {
        $attributes = [];

        foreach (explode(',', $message) as $attribute) {
            if ($attribute === '') {
                continue;
            }

            $separator = strpos($attribute, '=');

            if ($separator === false) {
                continue;
            }

            $key = substr($attribute, 0, $separator);
            $value = substr($attribute, $separator + 1);

            $attributes[$key] = $value;
        }

        return $attributes;
    }
}
