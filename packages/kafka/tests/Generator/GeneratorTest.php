<?php

declare(strict_types=1);

namespace Thesis\Kafka\Generator;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Kafka\Generator\Generator\NamespaceGenerator;
use Thesis\Kafka\Generator\SchemaSource\FilesystemSource;
use Thesis\Kafka\Generator\SchemaSource\StaticSource;
use Thesis\Kafka\Generator\Writer\InMemoryWriter;
use Thesis\Kafka\Protocol\Generated\ApiKey;

final class GeneratorTest
{
    #[Test]
    public function generatesHeaderWithFieldLevelFlexibleOverride(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "header",
                  "name": "RequestHeader",
                  "validVersions": "1-2",
                  "flexibleVersions": "2+",
                  "fields": [
                    {
                      "name": "RequestApiKey",
                      "type": "int16",
                      "versions": "1+",
                      "about": "The API key of this request."
                    },
                    {
                      "name": "ClientId",
                      "type": "string",
                      "versions": "1+",
                      "nullableVersions": "1+",
                      "flexibleVersions": "none",
                      "about": "The client ID string."
                    }
                  ]
                }
                JSON,
            [
                'RequestHeader.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\Decodable;
                    use Thesis\Kafka\Protocol\Encodable;
                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\UnknownTags;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class RequestHeader implements Encodable, Decodable
                    {
                        /**
                         * @param int $requestApiKey the API key of this request
                         * @param ?string $clientId the client ID string
                         * @param UnknownTags $unknownTags unknown flexible-version tagged fields
                         */
                        public function __construct(
                            public int $requestApiKey,
                            public ?string $clientId,
                            public UnknownTags $unknownTags = new UnknownTags(),
                        ) {}

                        public function encode(Writer $writer, int $version): void
                        {
                            $flexible = $version >= 2;
                            $writer->writeInt16($this->requestApiKey);
                            $writer->writeNullableString($this->clientId);

                            if ($flexible) {
                                $writer->writeTaggedFields($this->unknownTags);
                            }
                        }

                        public static function decode(Reader $reader, int $version): static
                        {
                            $flexible = $version >= 2;
                            $requestApiKey = $reader->readInt16();
                            $clientId = $reader->readNullableString();

                            if ($flexible) {
                                $unknownTags = $reader->readTaggedFields();
                            } else {
                                $unknownTags = new UnknownTags();
                            }

                            return new self($requestApiKey, $clientId, $unknownTags);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function generatesRequestWithInlineAndCommonStructs(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "request",
                  "name": "SampleRequest",
                  "apiKey": 42,
                  "listeners": ["broker"],
                  "validVersions": "0-1",
                  "flexibleVersions": "1+",
                  "fields": [
                    {
                      "name": "Filter",
                      "type": "Filter",
                      "versions": "0+",
                      "about": "Common filter."
                    },
                    {
                      "name": "Topics",
                      "type": "[]Topic",
                      "versions": "0+",
                      "about": "Inline topic list.",
                      "fields": [
                        {
                          "name": "Name",
                          "type": "string",
                          "versions": "0+",
                          "about": "Topic name."
                        }
                      ]
                    }
                  ],
                  "commonStructs": [
                    {
                      "name": "Filter",
                      "versions": "0+",
                      "fields": [
                        {
                          "name": "Pattern",
                          "type": "string",
                          "versions": "0+",
                          "nullableVersions": "0+",
                          "about": "Nullable pattern."
                        }
                      ]
                    }
                  ]
                }
                JSON,
            [
                'Listener.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    /**
                     * @api
                     * @generated
                     */
                    enum Listener: string
                    {
                        case Broker = 'broker';
                    }

                    PHP,
                'ApiKey.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\VersionRange;

                    /**
                     * @api
                     * @generated
                     */
                    enum ApiKey: int
                    {
                        case Sample = 42;

                        /**
                         * @return list<Listener>
                         */
                        public function listeners(): array
                        {
                            return match ($this) {
                                self::Sample => [Listener::Broker],
                            };
                        }

                        /**
                         * @no-named-arguments
                         */
                        public function requiresAnyListener(Listener ...$listeners): bool
                        {
                            $known = $this->listeners();

                            return array_any($listeners, static fn($listener) => \in_array($listener, $known, true));
                        }

                        public function clientVersionRange(): VersionRange
                        {
                            return match ($this) {
                                self::Sample => new VersionRange(0, 1),
                            };
                        }

                        public function isFlexibleVersion(int $apiVersion): bool
                        {
                            return match ($this) {
                                self::Sample => $apiVersion >= 1,
                            };
                        }

                        /**
                         * @return non-negative-int
                         */
                        public function requestHeaderVersion(int $apiVersion): int
                        {
                            return $this->isFlexibleVersion($apiVersion) ? 2 : 1;
                        }

                        /**
                         * @return non-negative-int
                         */
                        public function responseHeaderVersion(int $apiVersion): int
                        {
                            return $this->isFlexibleVersion($apiVersion) ? 1 : 0;
                        }
                    }

                    PHP,
                'SampleRequest.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\UnknownTags;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     * @template-implements Request<SampleResponse>
                     */
                    final readonly class SampleRequest implements Request
                    {
                        /**
                         * @param SampleRequest\Filter $filter common filter
                         * @param list<SampleRequest\Topic> $topics inline topic list
                         * @param UnknownTags $unknownTags unknown flexible-version tagged fields
                         */
                        public function __construct(
                            public SampleRequest\Filter $filter,
                            public array $topics,
                            public UnknownTags $unknownTags = new UnknownTags(),
                        ) {}

                        public function apiKey(): ApiKey
                        {
                            return ApiKey::Sample;
                        }

                        public function responseType(): string
                        {
                            return SampleResponse::class;
                        }

                        public function encode(Writer $writer, int $version): void
                        {
                            $flexible = $version >= 1;
                            $this->filter->encode($writer, $version);

                            if ($flexible) {
                                $writer->writeCompactArrayLength(\count($this->topics));
                            } else {
                                $writer->writeArrayLength(\count($this->topics));
                            }

                            foreach ($this->topics as $item) {
                                $item->encode($writer, $version);
                            }

                            if ($flexible) {
                                $writer->writeTaggedFields($this->unknownTags);
                            }
                        }
                    }

                    PHP,
                'SampleRequest/Filter.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated\SampleRequest;

                    use Thesis\Kafka\Protocol\Decodable;
                    use Thesis\Kafka\Protocol\Encodable;
                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\UnknownTags;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class Filter implements Encodable, Decodable
                    {
                        /**
                         * @param ?string $pattern nullable pattern
                         * @param UnknownTags $unknownTags unknown flexible-version tagged fields
                         */
                        public function __construct(
                            public ?string $pattern,
                            public UnknownTags $unknownTags = new UnknownTags(),
                        ) {}

                        public function encode(Writer $writer, int $version): void
                        {
                            $flexible = $version >= 1;

                            if ($flexible) {
                                $writer->writeCompactNullableString($this->pattern);
                            } else {
                                $writer->writeNullableString($this->pattern);
                            }

                            if ($flexible) {
                                $writer->writeTaggedFields($this->unknownTags);
                            }
                        }

                        public static function decode(Reader $reader, int $version): static
                        {
                            $flexible = $version >= 1;

                            if ($flexible) {
                                $pattern = $reader->readCompactNullableString();
                            } else {
                                $pattern = $reader->readNullableString();
                            }

                            if ($flexible) {
                                $unknownTags = $reader->readTaggedFields();
                            } else {
                                $unknownTags = new UnknownTags();
                            }

                            return new self($pattern, $unknownTags);
                        }
                    }

                    PHP,
                'SampleRequest/Topic.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated\SampleRequest;

                    use Thesis\Kafka\Protocol\Decodable;
                    use Thesis\Kafka\Protocol\Encodable;
                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\UnknownTags;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class Topic implements Encodable, Decodable
                    {
                        /**
                         * @param string $name topic name
                         * @param UnknownTags $unknownTags unknown flexible-version tagged fields
                         */
                        public function __construct(
                            public string $name,
                            public UnknownTags $unknownTags = new UnknownTags(),
                        ) {}

                        public function encode(Writer $writer, int $version): void
                        {
                            $flexible = $version >= 1;

                            if ($flexible) {
                                $writer->writeCompactString($this->name);
                            } else {
                                $writer->writeString($this->name);
                            }

                            if ($flexible) {
                                $writer->writeTaggedFields($this->unknownTags);
                            }
                        }

                        public static function decode(Reader $reader, int $version): static
                        {
                            $flexible = $version >= 1;

                            if ($flexible) {
                                $name = $reader->readCompactString();
                            } else {
                                $name = $reader->readString();
                            }

                            if ($flexible) {
                                $unknownTags = $reader->readTaggedFields();
                            } else {
                                $unknownTags = new UnknownTags();
                            }

                            return new self($name, $unknownTags);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function generatesVersionGatedNullableScalar(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "request",
                  "name": "NullableGateRequest",
                  "apiKey": 7,
                  "validVersions": "0-1",
                  "fields": [
                    {
                      "name": "Name",
                      "type": "string",
                      "versions": "0+",
                      "nullableVersions": "1+",
                      "about": "Version-gated nullable name."
                    }
                  ]
                }
                JSON,
            [
                'NullableGateRequest.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     * @template-implements Request<NullableGateResponse>
                     */
                    final readonly class NullableGateRequest implements Request
                    {
                        /**
                         * @param ?string $name version-gated nullable name
                         */
                        public function __construct(
                            public ?string $name,
                        ) {}

                        public function apiKey(): ApiKey
                        {
                            return ApiKey::NullableGate;
                        }

                        public function responseType(): string
                        {
                            return NullableGateResponse::class;
                        }

                        public function encode(Writer $writer, int $version): void
                        {
                            if ($version >= 1) {
                                $writer->writeNullableString($this->name);
                            } else {
                                if ($this->name === null) {
                                    throw new \UnexpectedValueException("Version {$version} requires field Name.");
                                }
                                $writer->writeString($this->name);
                            }
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function resolvesFlexibilityForEachNullableBranch(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "NullableFlexibleGateResponse",
                  "apiKey": 7,
                  "validVersions": "0-3",
                  "flexibleVersions": "2+",
                  "fields": [
                    {
                      "name": "Name",
                      "type": "string",
                      "versions": "0+",
                      "nullableVersions": "3+",
                      "about": "Nullable only in a flexible version."
                    },
                    {
                      "name": "Topics",
                      "type": "[]string",
                      "versions": "0+",
                      "nullableVersions": "1+",
                      "about": "Not nullable only in a non-flexible version."
                    }
                  ]
                }
                JSON,
            [
                'NullableFlexibleGateResponse.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\UnknownTags;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class NullableFlexibleGateResponse implements Response
                    {
                        /**
                         * @param ?string $name nullable only in a flexible version
                         * @param ?list<string> $topics not nullable only in a non-flexible version
                         * @param UnknownTags $unknownTags unknown flexible-version tagged fields
                         */
                        public function __construct(
                            public ?string $name,
                            public ?array $topics,
                            public UnknownTags $unknownTags = new UnknownTags(),
                        ) {}

                        public static function decode(Reader $reader, int $version): static
                        {
                            $flexible = $version >= 2;

                            if ($version >= 3) {
                                $name = $reader->readCompactNullableString();
                            } elseif ($flexible) {
                                $name = $reader->readCompactString();
                            } else {
                                $name = $reader->readString();
                            }

                            if ($version >= 1) {
                                if ($flexible) {
                                    $topicsCount = $reader->readCompactNullableArrayLength();
                                } else {
                                    $topicsCount = $reader->readNullableArrayLength();
                                }

                                if ($topicsCount === null) {
                                    $topics = null;
                                } else {
                                    $topics = [];

                                    for ($i = 0; $i < $topicsCount; ++$i) {
                                        if ($flexible) {
                                            $item = $reader->readCompactString();
                                        } else {
                                            $item = $reader->readString();
                                        }
                                        $topics[] = $item;
                                    }
                                }
                            } else {
                                $topicsCount = $reader->readArrayLength();
                                $topics = [];

                                for ($i = 0; $i < $topicsCount; ++$i) {
                                    if ($flexible) {
                                        $item = $reader->readCompactString();
                                    } else {
                                        $item = $reader->readString();
                                    }
                                    $topics[] = $item;
                                }
                            }

                            if ($flexible) {
                                $unknownTags = $reader->readTaggedFields();
                            } else {
                                $unknownTags = new UnknownTags();
                            }

                            return new self($name, $topics, $unknownTags);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function generatesNullableArraysAndRecords(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "PayloadResponse",
                  "validVersions": "0+",
                  "fields": [
                    {
                      "name": "Ids",
                      "type": "[]int32",
                      "versions": "0+",
                      "nullableVersions": "0+",
                      "about": "Nullable ids."
                    },
                    {
                      "name": "Payload",
                      "type": "records",
                      "versions": "0+",
                      "nullableVersions": "0+",
                      "about": "Nullable record batch."
                    }
                  ]
                }
                JSON,
            [
                'PayloadResponse.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\Reader;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class PayloadResponse implements Response
                    {
                        /**
                         * @param ?list<int> $ids nullable ids
                         * @param ?string $payload nullable record batch
                         */
                        public function __construct(
                            public ?array $ids,
                            public ?string $payload,
                        ) {}

                        public static function decode(Reader $reader, int $version): static
                        {
                            $idsCount = $reader->readNullableArrayLength();

                            if ($idsCount === null) {
                                $ids = null;
                            } else {
                                $ids = [];

                                for ($i = 0; $i < $idsCount; ++$i) {
                                    $item = $reader->readInt32();
                                    $ids[] = $item;
                                }
                            }
                            $payload = $reader->readNullableBytes();

                            return new self($ids, $payload);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function generatesDefaultsForDifferentScalarTypes(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "DefaultsResponse",
                  "validVersions": "0-1",
                  "fields": [
                    {
                      "name": "ErrorCode",
                      "type": "int16",
                      "versions": "0+",
                      "about": "Top-level error."
                    },
                    {
                      "name": "RetryCount",
                      "type": "int32",
                      "versions": "1+",
                      "default": -1,
                      "about": "Retry count."
                    },
                    {
                      "name": "Label",
                      "type": "string",
                      "versions": "1+",
                      "default": "foo",
                      "about": "Default label."
                    },
                    {
                      "name": "Enabled",
                      "type": "bool",
                      "versions": "1+",
                      "default": false,
                      "about": "Default flag."
                    }
                  ]
                }
                JSON,
            [
                'DefaultsResponse.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\Reader;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class DefaultsResponse implements Response
                    {
                        /**
                         * @param int $errorCode top-level error
                         * @param int $retryCount retry count
                         * @param string $label default label
                         * @param bool $enabled default flag
                         */
                        public function __construct(
                            public int $errorCode,
                            public int $retryCount,
                            public string $label,
                            public bool $enabled,
                        ) {}

                        public static function decode(Reader $reader, int $version): static
                        {
                            $errorCode = $reader->readInt16();
                            $retryCount = -1;

                            if ($version >= 1) {
                                $retryCount = $reader->readInt32();
                            }
                            $label = 'foo';

                            if ($version >= 1) {
                                $label = $reader->readString();
                            }
                            $enabled = false;

                            if ($version >= 1) {
                                $enabled = $reader->readBool();
                            }

                            return new self($errorCode, $retryCount, $label, $enabled);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function generatesNestedInlineStructs(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "NestedResponse",
                  "validVersions": "0+",
                  "fields": [
                    {
                      "name": "Outer",
                      "type": "Outer",
                      "versions": "0+",
                      "about": "Outer struct.",
                      "fields": [
                        {
                          "name": "Inner",
                          "type": "Inner",
                          "versions": "0+",
                          "about": "Inner struct.",
                          "fields": [
                            {
                              "name": "Value",
                              "type": "string",
                              "versions": "0+",
                              "about": "Nested value."
                            }
                          ]
                        }
                      ]
                    }
                  ]
                }
                JSON,
            [
                'NestedResponse/Outer.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated\NestedResponse;

                    use Thesis\Kafka\Protocol\Decodable;
                    use Thesis\Kafka\Protocol\Encodable;
                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class Outer implements Encodable, Decodable
                    {
                        /**
                         * @param Outer\Inner $inner inner struct
                         */
                        public function __construct(
                            public Outer\Inner $inner,
                        ) {}

                        public function encode(Writer $writer, int $version): void
                        {
                            $this->inner->encode($writer, $version);
                        }

                        public static function decode(Reader $reader, int $version): static
                        {
                            $inner = Outer\Inner::decode($reader, $version);

                            return new self($inner);
                        }
                    }

                    PHP,
                'NestedResponse/Outer/Inner.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated\NestedResponse\Outer;

                    use Thesis\Kafka\Protocol\Decodable;
                    use Thesis\Kafka\Protocol\Encodable;
                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class Inner implements Encodable, Decodable
                    {
                        /**
                         * @param string $value nested value
                         */
                        public function __construct(
                            public string $value,
                        ) {}

                        public function encode(Writer $writer, int $version): void
                        {
                            $writer->writeString($this->value);
                        }

                        public static function decode(Reader $reader, int $version): static
                        {
                            $value = $reader->readString();

                            return new self($value);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function generatesResponseWithKnownTaggedFieldsAndDefaults(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "TaggedResponse",
                  "validVersions": "0+",
                  "flexibleVersions": "0+",
                  "fields": [
                    {
                      "name": "ErrorCode",
                      "type": "int16",
                      "versions": "0+",
                      "about": "Top-level error."
                    },
                    {
                      "name": "ThrottleTimeMs",
                      "type": "int32",
                      "versions": "0+",
                      "taggedVersions": "0+",
                      "tag": 0,
                      "default": 0,
                      "about": "Tagged throttle."
                    },
                    {
                      "name": "Meta",
                      "type": "Meta",
                      "versions": "0+",
                      "taggedVersions": "0+",
                      "tag": 1,
                      "about": "Tagged meta.",
                      "fields": [
                        {
                          "name": "LeaderId",
                          "type": "int32",
                          "versions": "0+",
                          "default": -1,
                          "about": "Leader id."
                        }
                      ]
                    }
                  ]
                }
                JSON,
            [
                'TaggedResponse.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated;

                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\UnknownTags;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class TaggedResponse implements Response
                    {
                        /**
                         * @param int $errorCode top-level error
                         * @param int $throttleTimeMs tagged throttle
                         * @param TaggedResponse\Meta $meta tagged meta
                         * @param UnknownTags $unknownTags unknown flexible-version tagged fields
                         */
                        public function __construct(
                            public int $errorCode,
                            public int $throttleTimeMs,
                            public TaggedResponse\Meta $meta,
                            public UnknownTags $unknownTags = new UnknownTags(),
                        ) {}

                        public static function decode(Reader $reader, int $version): static
                        {
                            $errorCode = $reader->readInt16();
                            $unknownTags = $reader->readTaggedFields();

                            if (isset($unknownTags[0])) {
                                $tagReader = new Reader($unknownTags[0]);
                                $throttleTimeMs = $tagReader->readInt32();
                                unset($unknownTags[0]);
                            } else {
                                $throttleTimeMs = 0;
                            }

                            if (isset($unknownTags[1])) {
                                $tagReader = new Reader($unknownTags[1]);
                                $meta = TaggedResponse\Meta::decode($tagReader, $version);
                                unset($unknownTags[1]);
                            } else {
                                $meta = new TaggedResponse\Meta(-1);
                            }

                            return new self($errorCode, $throttleTimeMs, $meta, $unknownTags);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function keepsBrokerOnlyVersionsOutOfClientRange(): void
    {
        $apiKey = self::generate(self::sampleRequest('0-5'), ['Sample' => 3])->files['ApiKey.php'] ?? '';

        Assert::string($apiKey)->contains('self::Sample => new VersionRange(0, 3),');
    }

    #[Test]
    public function failsOnLastClientVersionOfUnknownApiKey(): void
    {
        Expect
            ::exception(\LogicException::class)
            ->withMessage("The last client version is set for API key 'Missing', but no request schema has this API key.")
        ;

        self::generate(self::sampleRequest('0-5'), ['Sample' => 3, 'Missing' => 1]);
    }

    #[Test]
    public function failsOnLastClientVersionAboveValidVersions(): void
    {
        Expect
            ::exception(\LogicException::class)
            ->withMessage("The last client version 6 of API key 'Sample' is outside of its valid versions 0-5.")
        ;

        self::generate(self::sampleRequest('0-5'), ['Sample' => 6]);
    }

    #[Test]
    public function failsOnLastClientVersionBelowValidVersions(): void
    {
        Expect
            ::exception(\LogicException::class)
            ->withMessage("The last client version 0 of API key 'Sample' is outside of its valid versions 1-5.")
        ;

        self::generate(self::sampleRequest('1-5'), ['Sample' => 0]);
    }

    #[Test]
    public function keepsUnstableLatestVersionOutOfClientRange(): void
    {
        $unstable = self::generate(self::sampleRequest('0-6', latestVersionUnstable: true))->files['ApiKey.php'] ?? '';
        $stable = self::generate(self::sampleRequest('0-6'))->files['ApiKey.php'] ?? '';

        Assert::string($unstable)->contains('self::Sample => new VersionRange(0, 5),');
        Assert::string($stable)->contains('self::Sample => new VersionRange(0, 6),');
    }

    #[Test]
    public function generatedCodeIsUpToDate(): void
    {
        $package = \dirname(__DIR__, 2);
        $output = "{$package}/" . Generator::OUTPUT_DIR;

        $writer = new InMemoryWriter();
        Generator::forPackage($writer)->generate(new FilesystemSource(["{$package}/codegen/schemas/messages"]));

        foreach ($writer->files as $path => $contents) {
            Assert::same(
                actual: @file_get_contents("{$output}/{$path}"),
                expected: $contents,
                message: "{$path} is outdated: run `php packages/kafka/codegen/generate.php`.",
            );
        }

        $files = new \RecursiveIteratorIterator(
            iterator: new \RecursiveDirectoryIterator($output, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $path = substr($file->getPathname(), \strlen($output) + 1);

            Assert::true(
                actual: isset($writer->files[$path]),
                message: "{$path} is no longer generated: run `php packages/kafka/codegen/generate.php`.",
            );
        }
    }

    #[Test]
    public function realSchemasHaveClientVersionRanges(): void
    {
        $addPartitionsToTxn = ApiKey::AddPartitionsToTxn->clientVersionRange();
        $initProducerId = ApiKey::InitProducerId->clientVersionRange();

        Assert::same(actual: [$addPartitionsToTxn->min, $addPartitionsToTxn->max], expected: [0, 3]);
        Assert::same(actual: [$initProducerId->min, $initProducerId->max], expected: [0, 5]);
    }

    #[Test]
    public function writesAndReadsNullMarkerOfNullableStruct(): void
    {
        self::assertSameContent(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "NullableStructResponse",
                  "validVersions": "0-1",
                  "fields": [
                    {
                      "name": "Outer",
                      "type": "Outer",
                      "versions": "0+",
                      "about": "Outer struct.",
                      "fields": [
                        {
                          "name": "Always",
                          "type": "Always",
                          "versions": "0+",
                          "nullableVersions": "0+",
                          "about": "Nullable in all versions.",
                          "fields": [
                            { "name": "Value", "type": "int32", "versions": "0+", "about": "A value." }
                          ]
                        },
                        {
                          "name": "Gated",
                          "type": "Gated",
                          "versions": "0+",
                          "nullableVersions": "1+",
                          "about": "Nullable in version 1 only.",
                          "fields": [
                            { "name": "Value", "type": "int32", "versions": "0+", "about": "A value." }
                          ]
                        }
                      ]
                    }
                  ]
                }
                JSON,
            [
                'NullableStructResponse/Outer.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Thesis\Kafka\Protocol\Generated\NullableStructResponse;

                    use Thesis\Kafka\Protocol\Decodable;
                    use Thesis\Kafka\Protocol\Encodable;
                    use Thesis\Kafka\Protocol\Reader;
                    use Thesis\Kafka\Protocol\Writer;

                    /**
                     * @api
                     * @generated
                     */
                    final readonly class Outer implements Encodable, Decodable
                    {
                        /**
                         * @param ?Outer\Always $always nullable in all versions
                         * @param ?Outer\Gated $gated nullable in version 1 only
                         */
                        public function __construct(
                            public ?Outer\Always $always,
                            public ?Outer\Gated $gated,
                        ) {}

                        public function encode(Writer $writer, int $version): void
                        {
                            $writer->writeInt8($this->always === null ? -1 : 1);
                            $this->always?->encode($writer, $version);

                            if ($version >= 1) {
                                $writer->writeInt8($this->gated === null ? -1 : 1);
                                $this->gated?->encode($writer, $version);
                            } else {
                                if ($this->gated === null) {
                                    throw new \UnexpectedValueException("Version {$version} requires field Gated.");
                                }
                                $this->gated->encode($writer, $version);
                            }
                        }

                        public static function decode(Reader $reader, int $version): static
                        {
                            if ($reader->readInt8() < 0) {
                                $always = null;
                            } else {
                                $always = Outer\Always::decode($reader, $version);
                            }

                            if ($version >= 1) {
                                if ($reader->readInt8() < 0) {
                                    $gated = null;
                                } else {
                                    $gated = Outer\Gated::decode($reader, $version);
                                }
                            } else {
                                $gated = Outer\Gated::decode($reader, $version);
                            }

                            return new self($always, $gated);
                        }
                    }

                    PHP,
            ],
        );
    }

    #[Test]
    public function failsOnNullableStructInTaggedField(): void
    {
        Expect
            ::exception(\LogicException::class)
            ->withMessage("Field 'Meta' is a nullable struct in a tagged field. The generator does not support it.")
        ;

        self::generate(
            <<<'JSON'
                {
                  "type": "response",
                  "name": "TaggedNullableResponse",
                  "validVersions": "0+",
                  "flexibleVersions": "0+",
                  "fields": [
                    {
                      "name": "Meta",
                      "type": "Meta",
                      "versions": "0+",
                      "taggedVersions": "0+",
                      "nullableVersions": "0+",
                      "tag": 0,
                      "about": "Tagged nullable meta.",
                      "fields": [
                        { "name": "LeaderId", "type": "int32", "versions": "0+", "about": "Leader id." }
                      ]
                    }
                  ]
                }
                JSON,
        );
    }

    /**
     * @param non-empty-string $validVersions
     * @return non-empty-string
     */
    private static function sampleRequest(string $validVersions, bool $latestVersionUnstable = false): string
    {
        $unstable = $latestVersionUnstable ? 'true' : 'false';

        return <<<JSON
            {
              "type": "request",
              "name": "SampleRequest",
              "apiKey": 42,
              "latestVersionUnstable": {$unstable},
              "validVersions": "{$validVersions}",
              "fields": [
                { "name": "Name", "type": "string", "versions": "0+", "about": "A name." }
              ]
            }
            JSON;
    }

    /**
     * @param non-empty-string $json
     * @param array<non-empty-string, non-negative-int> $lastClientVersions
     */
    private static function generate(string $json, array $lastClientVersions = []): InMemoryWriter
    {
        $writer = new InMemoryWriter();

        $generator = new Generator(
            fs: $writer,
            protocolNs: new NamespaceGenerator('Thesis\Kafka\Protocol'),
            generatedNs: new NamespaceGenerator('Thesis\Kafka\Protocol\Generated'),
            lastClientVersions: $lastClientVersions,
        );

        $generator->generate(new StaticSource([$json]));

        return $writer;
    }

    /**
     * @param non-empty-string $json
     * @param array<non-empty-string, non-empty-string> $classes
     */
    private static function assertSameContent(
        string $json,
        array $classes,
    ): void {
        $writer = self::generate($json);

        foreach ($classes as $path => $class) {
            Assert::same(actual: $writer->files[$path] ?? null, expected: $class);
        }
    }
}
