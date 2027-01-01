<?php

declare(strict_types=1);

namespace Thesis\Kafka\Protocol\Generated;

use Ramsey\Uuid\UuidInterface;
use Thesis\Kafka\Protocol\UnknownTags;
use Thesis\Kafka\Protocol\Writer;

/**
 * @api
 * @generated
 * @template-implements Request<ControllerRegistrationResponse>
 */
final readonly class ControllerRegistrationRequest implements Request
{
    public ApiKey $apiKey = ApiKey::ControllerRegistration;

    /**
     * @var class-string<ControllerRegistrationResponse>
     */
    public string $responseType = ControllerRegistrationResponse::class;

    /**
     * @param int $controllerId the ID of the controller to register
     * @param UuidInterface $incarnationId the controller incarnation ID, which is unique to each process run
     * @param bool $zkMigrationReady set if the required configurations for ZK migration are present
     * @param list<ControllerRegistrationRequest\Listener> $listeners the listeners of this controller
     * @param list<ControllerRegistrationRequest\Feature> $features the features on this controller
     * @param UnknownTags $unknownTags unknown flexible-version tagged fields
     */
    public function __construct(
        public int $controllerId,
        public UuidInterface $incarnationId,
        public bool $zkMigrationReady,
        public array $listeners,
        public array $features,
        public UnknownTags $unknownTags = new UnknownTags(),
    ) {}

    public function encode(Writer $writer, int $version): void
    {
        $writer->writeInt32($this->controllerId);
        $writer->writeUuid($this->incarnationId);
        $writer->writeBool($this->zkMigrationReady);
        $writer->writeCompactArrayLength(\count($this->listeners));

        foreach ($this->listeners as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeCompactArrayLength(\count($this->features));

        foreach ($this->features as $item) {
            $item->encode($writer, $version);
        }
        $writer->writeTaggedFields($this->unknownTags);
    }
}
