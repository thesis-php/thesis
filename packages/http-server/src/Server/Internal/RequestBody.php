<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Http\Body\InMemory;
use Thesis\Http\Body\Internal\IncomingBody;
use Thesis\Http\BodyReader;
use Thesis\Http\Headers;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\RequestBody as RequestBodyInterface;
use function Thesis\exceptionally;
use const Thesis\Http\DEFAULT_BUFFER_LIMIT;

/**
 * @internal
 * @phpstan-import-type QueryParams from Request
 */
final class RequestBody extends IncomingBody implements RequestBodyInterface
{
    /**
     * @param non-empty-string|BodyReader $body
     */
    public function __construct(
        string|BodyReader $body,
        private readonly Headers $headers,
    ) {
        parent::__construct(\is_string($body) ? new InMemory($body) : $body);
    }

    public function readUrlEncodedForm(int $limit = DEFAULT_BUFFER_LIMIT): array
    {
        $bytes = $this->readBytes($limit);

        // PHP only warns about excessive nesting when display_errors is off.
        $display = null;

        // An if condition performs the same boolean conversion as the cast required by static analysis.
        if (/* @infection-ignore CastBool */ (bool) \ini_get('display_errors')) {
            $display = ini_set('display_errors', '0');

            if ($display === false) {
                throw new \RuntimeException('Cannot disable display_errors to detect PHP form nesting overflow.');
            }
        }

        try {
            return exceptionally(static function () use ($bytes) {
                parse_str($bytes, $fields);

                /** @var QueryParams $fields */
                return $fields;
            }, E_WARNING);
        } catch (\ErrorException $error) {
            throw new \OverflowException($error->getMessage(), previous: $error);
        } finally {
            if ($display !== null) {
                ini_set('display_errors', $display);
            }
        }
    }

    public function readMultipartForm(int $maxParts = 1000, int $maxHeaderBytes = 16 * 1024): \Traversable
    {
        return MultipartReader::parts(
            incoming: $this,
            contentType: $this->headers->get('content-type'),
            maxParts: $maxParts,
            maxHeaderBytes: $maxHeaderBytes,
        );
    }
}
