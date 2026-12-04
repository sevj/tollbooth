<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Switchyard\Kit\Reference\ReferencePreloaderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\Suite\ReferencedObjects;

/**
 * Turns "tollbooth:reception:{id}" into a link to the reception, for the "Started by" of a Fluxx run a
 * webhook, file or mail started.
 *
 * @internal
 */
final readonly class InboundReferenceResolver implements ObjectReferenceResolverInterface, ReferencePreloaderInterface
{
    public function __construct(
        private ReferencedObjects $objects,
        private UrlGeneratorInterface $urls,
        private DashboardAccess $access,
    ) {
    }

    public function preload(array $references): void
    {
        $this->objects->preload($references);
    }

    public function resolve(ObjectReference $reference): ?ResolvedReference
    {
        if ('tollbooth' !== $reference->product || 'reception' !== $reference->type || 1 !== preg_match('/^[0-9a-f]{26}$/', $reference->id)) {
            return null;
        }

        $reception = $this->objects->reception($reference->id);
        if (null === $reception || !$this->access->can('view')) {
            return null;
        }

        return new ResolvedReference(
            $reference,
            $this->urls->generate(Routes::INBOUND_RECEPTION, ['id' => $reception->id]),
            \sprintf('Tollbooth · %s · %s', $reception->source, $reception->metadata['name'] ?? $reception->externalId ?? $reception->id),
        );
    }
}
