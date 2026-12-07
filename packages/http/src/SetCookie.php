<?php

declare(strict_types=1);

namespace Thesis\Http;

use Time\Duration;
use function Thesis\Http\Server\Internal\isToken;
use function Thesis\Time\toSec;
use const Thesis\Time\ZERO_DURATION;

/**
 * @api
 */
final readonly class SetCookie
{
    /**
     * @throws \ValueError if a cookie attribute is invalid
     */
    public static function expire(
        string $name,
        string $path = '/',
        ?string $domain = null,
        bool $secure = true,
        bool $httpOnly = true,
        SameSite $sameSite = SameSite::Lax,
    ): self {
        return new self(
            name: $name,
            value: '',
            path: $path,
            domain: $domain,
            maxAge: ZERO_DURATION,
            secure: $secure,
            httpOnly: $httpOnly,
            sameSite: $sameSite,
        );
    }

    /**
     * @throws \ValueError if a cookie attribute is invalid
     */
    public function __construct(
        public string $name,
        public string $value,
        public string $path = '/',
        public ?string $domain = null,
        public ?Duration $maxAge = null,
        public bool $secure = true,
        public bool $httpOnly = true,
        public SameSite $sameSite = SameSite::Lax,
    ) {
        if (!isToken($name)) {
            throw new \ValueError('A cookie name must be an HTTP token.');
        }

        if (preg_match('/[^\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]/', $value) === 1) {
            throw new \ValueError('A cookie value must contain only cookie octets.');
        }

        if (!str_starts_with($path, '/') || preg_match('/[^\x20-\x3A\x3C-\x7E]/', $path) === 1) {
            throw new \ValueError('A cookie path must start with / and contain only printable ASCII other than a semicolon.');
        }

        if ($domain !== null && (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || str_ends_with($domain, '.'))) {
            throw new \ValueError('A cookie domain must be a host name without a trailing dot.');
        }

        if ($sameSite === SameSite::None && !$secure) {
            throw new \ValueError('SameSite=None requires a secure cookie.');
        }
    }

    public function toString(): string
    {
        $line = $this->name . '=' . $this->value . '; Path=' . $this->path;

        if ($this->domain !== null) {
            $line .= '; Domain=' . $this->domain;
        }

        if ($this->maxAge !== null) {
            $line .= '; Max-Age=' . max(0, toSec($this->maxAge, \RoundingMode::PositiveInfinity));
        }

        if ($this->secure) {
            $line .= '; Secure';
        }

        if ($this->httpOnly) {
            $line .= '; HttpOnly';
        }

        return $line . '; SameSite=' . $this->sameSite->value;
    }
}
