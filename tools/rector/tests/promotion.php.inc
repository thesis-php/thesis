<?php

namespace Example;

/** @api */
final class Delivery
{
    /**
     * @internal
     * @param positive-int $id
     */
    public function __construct(
        private readonly string $secret,
        public readonly int $id = 1,
        public private(set) bool $settled = false,
    ) {
        echo $this->id;
    }

    public function settle(): void
    {
        $this->settled = true;
    }
}

/** @api */
final readonly class Message
{
    public string $body;

    public function __construct(string $body)
    {
        $this->body = $body;
    }
}

/** @internal */
final readonly class Hidden
{
    /** @internal */
    public function __construct(public int $id) {}
}
-----
<?php

namespace Example;

/** @api */
final class Delivery
{
    /**
     * @var positive-int
     */
    public readonly int $id;
    public private(set) bool $settled;
    /**
     * @internal
     * @param positive-int $id
     */
    public function __construct(
        private readonly string $secret,
        int $id = 1,
        bool $settled = false,
    ) {
        $this->id = $id;
        $this->settled = $settled;
        echo $this->id;
    }

    public function settle(): void
    {
        $this->settled = true;
    }
}

/** @api */
final readonly class Message
{
    public function __construct(public string $body)
    {
    }
}

/** @internal */
final readonly class Hidden
{
    /** @internal */
    public function __construct(public int $id) {}
}
