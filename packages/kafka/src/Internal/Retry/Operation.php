<?php

declare(strict_types=1);

namespace Thesis\Kafka\Internal\Retry;

use Thesis\Kafka\Exception;
use Thesis\Kafka\Internal\ContextLogger;
use Thesis\Kafka\Protocol\ErrorCode;
use Thesis\Kafka\Protocol\Generated;
use function Thesis\Async\delay;
use function Thesis\Kafka\Internal\backoff;
use function Thesis\Kafka\Internal\isNetwork;

/**
 * Repeats a request after a retriable error of the broker or a network error, with a backoff.
 * The time limit of the caller bounds the attempts and the delays between them.
 *
 * @internal
 * @template T of Generated\Response
 */
final readonly class Operation
{
    /**
     * @param \Closure(T): ErrorCode $errorOf
     * @param positive-int $maxAttempts
     */
    public function __construct(
        public \Closure $errorOf,
        public ContextLogger $logger,
        public int $maxAttempts = 5,
    ) {}

    /**
     * @param callable(): T $operation
     * @return T the response without an error, or the response of the last attempt with its error
     * @throws Exception a network error of the last attempt, or an error that is not a network error
     */
    public function run(callable $operation): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                $response = $operation();
                $error = ($this->errorOf)($response);

                if ($error === ErrorCode::None) {
                    return $response;
                }

                if (!$error->isRetriable() || $attempt >= $this->maxAttempts) {
                    // @infection-ignore-all
                    $this->logger->error('operation failed after retries', [
                        'attempt' => $attempt,
                        'maxAttempts' => $this->maxAttempts,
                        'error' => $error->name,
                    ]);

                    return $response;
                }

                // @infection-ignore-all
                $this->logger->warning('operation failed, retrying', [
                    'attempt' => $attempt,
                    'maxAttempts' => $this->maxAttempts,
                    'error' => $error->name,
                ]);
            } catch (Exception $exception) {
                if (!isNetwork($exception) || $attempt >= $this->maxAttempts) {
                    // @infection-ignore-all
                    $this->logger->error('operation failed after retries', [
                        'attempt' => $attempt,
                        'maxAttempts' => $this->maxAttempts,
                        'exception' => $exception,
                    ]);

                    throw $exception;
                }
            }

            delay(backoff($attempt));
        }
    }
}
