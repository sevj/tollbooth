<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Requests;

use Switchyard\Kit\Correlation\CausedObject;
use Switchyard\Kit\Correlation\CausedObjects;
use Tollbooth\Monitoring\CallRecord;

/**
 * What the other Switchyard products started because of an API call or a reception (the Fluxx runs its handler
 * launched), through switchyard-kit's CausedObjects, drawn in Tollbooth's own layout. Without
 * switchyard-contracts, the kit registers no CausedObjects and a call started nothing that can be shown.
 *
 * @internal
 */
final readonly class StartedObjects
{
    public function __construct(
        private ?CausedObjects $caused = null,
    ) {
    }

    /**
     * @return list<array{reference: string, label: string, url: ?string}>
     */
    public function of(CallRecord $call): array
    {
        return $this->by('call', $call->id);
    }

    /**
     * What a Tollbooth object ("call", "reception") started in the other products.
     *
     * @return list<array{reference: string, label: string, url: ?string}>
     */
    public function by(string $type, string $id): array
    {
        if (null === $this->caused) {
            return [];
        }

        return array_map(
            static fn (CausedObject $object): array => ['reference' => (string) $object->reference, 'label' => $object->label, 'url' => $object->url],
            $this->caused->of('tollbooth:'.$type.':'.$id),
        );
    }
}
