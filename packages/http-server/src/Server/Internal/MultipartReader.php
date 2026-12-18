<?php

declare(strict_types=1);

namespace Thesis\Http\Server\Internal;

use Thesis\Http\BodyReader;
use Thesis\Http\BodyReader\Internal\IncomingBody;
use Thesis\Http\Headers;
use Thesis\Http\Internal\Http1\Fields;
use Thesis\Http\Internal\Http1\MalformedMessage;
use Thesis\Http\Server\InvalidMultipartForm;
use Thesis\Http\Server\MultipartPart;
use Thesis\Io\StreamClosed;

/**
 * @internal
 */
final class MultipartReader
{
    // The block size controls buffering while scanning or draining the same bytes.
    // @infection-ignore DecrementInteger, IncrementInteger
    private const int READ_SIZE = 8192;

    // A virtual CRLF lets the first delimiter use the same scanner as every later delimiter.
    private string $buffer = "\r\n";

    private bool $last = false;

    private bool $closed = false;

    private bool $eof = false;

    private function __construct(
        private readonly BodyReader $body,
        private readonly string $marker,
    ) {}

    /**
     * @param positive-int $maxParts
     * @param positive-int $maxHeaderBytes
     * @return \Traversable<int, MultipartPart>
     */
    public static function parts(
        IncomingBody $incoming,
        ?string $contentType,
        int $maxParts,
        int $maxHeaderBytes,
    ): \Traversable {
        $body = $incoming->takeReader();

        try {
            $parameters = self::parameters($contentType ?? '', 'multipart/form-data');
            $boundary = $parameters['boundary'] ?? '';

            if (preg_match("~^[0-9A-Za-z'()+_,./:=? -]{1,70}\\z~", $boundary) !== 1 || str_ends_with($boundary, ' ')) {
                throw new InvalidMultipartForm('Invalid multipart boundary.');
            }

            return new self($body, "\r\n--" . $boundary)->iterate($incoming, $maxParts, $maxHeaderBytes);
        } catch (InvalidMultipartForm $error) {
            $body->close();

            throw $error;
        }
    }

    /**
     * @param positive-int $maxParts
     * @param positive-int $maxHeaderBytes
     * @return \Generator<int, MultipartPart>
     */
    private function iterate(IncomingBody $incoming, int $maxParts, int $maxHeaderBytes): \Generator
    {
        try {
            while ($this->readPart(self::READ_SIZE) !== null) {
                // Skip the preamble.
            }

            for ($index = 0; !$this->last; ++$index) {
                if ($index === $maxParts) {
                    throw new InvalidMultipartForm('The multipart form exceeds its part limit.');
                }

                $headers = $this->headers($maxHeaderBytes);
                $params = self::parameters($headers->get('content-disposition') ?? '', 'form-data');
                $part = new MultipartPart(
                    name: $params['name'] ?? throw new InvalidMultipartForm('A multipart field needs a name.'),
                    filename: $params['filename'] ?? null,
                    contentType: $headers->get('content-type'),
                    reader: $this,
                );

                yield $part;

                while ($part->read(self::READ_SIZE) !== null);
            }

            // The HTTP body can contain an epilogue after the closing multipart boundary.
            while ($this->body->read(self::READ_SIZE) !== null);
            $incoming->saveTrailers($this->body);
        } finally {
            $this->close();
        }
    }

    /**
     * @param positive-int $max
     * @return ?non-empty-string
     */
    public function readPart(int $max): ?string
    {
        while (!$this->closed) {
            $offset = strpos($this->buffer, $this->marker);

            if ($offset === 0) {
                $end = $this->delimiterEnd();

                if ($end !== null) {
                    $this->buffer = substr($this->buffer, $end);

                    return null;
                }

                // The rejected marker starts with CRLF. Skipping the LF too only changes the short read size.
                // @infection-ignore IncrementInteger
                $offset = 1;
            }

            if ($offset === false) {
                // Only a suffix starting with CR can become a delimiter on the next read.
                $offset = \strlen($this->buffer);
                $cr = strrpos($this->buffer, "\r");

                // A complete marker would already have been found by strpos().
                if ($cr !== false && /* @infection-ignore LessThan */ $offset - $cr < \strlen($this->marker)
                    && str_starts_with($this->marker, substr($this->buffer, $cr))) {
                    $offset = $cr;
                }
            }

            if ($offset > 0) {
                $length = min($max, $offset);
                $bytes = substr($this->buffer, 0, $length);
                $this->buffer = substr($this->buffer, $length);
                \assert($bytes !== '');

                return $bytes;
            }

            $this->requireMore();
        }

        throw new StreamClosed('The multipart form is closed.');
    }

    private function delimiterEnd(): ?int
    {
        $offset = \strlen($this->marker);

        if (!isset($this->buffer[$offset])) {
            $this->fill();
        }

        if (($this->buffer[$offset] ?? '') === '-' && !isset($this->buffer[$offset + 1])) {
            $this->fill();
        }

        $last = substr($this->buffer, $offset, 2) === '--';

        if ($last) {
            $offset += 2;
        }

        $start = $offset;
        do {
            $offset += strspn($this->buffer, " \t", $offset);

            if ($offset - $start > 1024) {
                throw new InvalidMultipartForm('The multipart delimiter padding exceeds 1024 bytes.');
            }

            if (isset($this->buffer[$offset + 1]) || ($this->buffer[$offset] ?? "\r") !== "\r") {
                break;
            }
        } while ($this->fill());

        if (substr($this->buffer, $offset, 2) === "\r\n") {
            $offset += 2;
        } elseif (!$last || $offset !== \strlen($this->buffer)) {
            return null;
        }

        $this->last = $last;

        return $offset;
    }

    /**
     * @param positive-int $limit
     */
    private function headers(int $limit): Headers
    {
        $start = 0;

        while (true) {
            $end = strpos($this->buffer, "\r\n\r\n", $start);

            if ($end !== false) {
                break;
            }

            if (\strlen($this->buffer) >= $limit) {
                throw new InvalidMultipartForm('The multipart headers exceed their byte limit.');
            }
            // Three bytes of overlap can start a split delimiter. A fourth byte only repeats the previous scan.
            $start = max(0, \strlen($this->buffer) - /* @infection-ignore IncrementInteger */ 3);
            $this->requireMore();
        }

        if ($end + 4 > $limit) {
            throw new InvalidMultipartForm('The multipart headers exceed their byte limit.');
        }
        $lines = explode("\r\n", substr($this->buffer, 0, $end));
        $this->buffer = substr($this->buffer, $end + 4);

        try {
            return new Headers(Fields::lines($lines, $limit));
        } catch (MalformedMessage $error) {
            throw new InvalidMultipartForm($error->getMessage(), previous: $error);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function parameters(string $header, string $expected): array
    {
        $offset = strcspn($header, ';');

        if (strcasecmp(trim(substr($header, 0, $offset)), $expected) !== 0) {
            throw new InvalidMultipartForm("Expected {$expected}.");
        }

        $parameters = [];
        $pattern = <<<'REGEX'
            ~\G;[ \t]*([!#$%&'*+.^_`|\~a-zA-Z0-9-]+)=("(?:[^"\\]++|\\.)*+"|[!#$%&'*+.^_`|\~a-zA-Z0-9-]+)[ \t]*~
            REGEX;

        while ($offset < \strlen($header)) {
            if (preg_match($pattern, $header, $match, offset: $offset) !== 1) {
                throw new InvalidMultipartForm("Invalid {$expected} parameter.");
            }
            $name = strtolower($match[1]);

            if (isset($parameters[$name])) {
                throw new InvalidMultipartForm("Duplicate {$expected} parameter.");
            }
            $value = $match[2];
            // The fixed unescape pattern matches one byte at a time and returns a string.
            // @infection-ignore CastString
            $parameters[$name] = $value[0] === '"'
                ? (string) preg_replace('~\\\(.)~s', '$1', substr($value, 1, -1))
                : $value;
            $offset += \strlen($match[0]);
        }

        return $parameters;
    }

    private function fill(): bool
    {
        if ($this->eof) {
            return false;
        }

        $bytes = $this->body->read(self::READ_SIZE);

        if ($this->closed) {
            throw new StreamClosed('The multipart form is closed.');
        }

        if ($bytes === null) {
            $this->eof = true;

            // Reporting one more fill at EOF leaves the buffer unchanged and the next fill returns false.
            // @infection-ignore FalseValue, ReturnRemoval
            return false;
        }

        $this->buffer .= $bytes;

        return true;
    }

    private function requireMore(): void
    {
        if (!$this->fill()) {
            throw new InvalidMultipartForm('Unexpected end of multipart form.');
        }
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->body->close();
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
