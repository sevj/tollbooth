<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Inbound\ReceptionStoreInterface;

/**
 * Turns "tollbooth:reception:{id}" into a link to the reception, for the "Started by" of a Fluxx run a
 * webhook, file or mail started.
 *
 * @internal
 */
final readonly class InboundReferenceResolver implements ObjectReferenceResolverInterface
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private DashboardAccess $access,
    ) {
    }

    public function resolve(ObjectReference $reference): ?ResolvedReference
    {
        if ('tollbooth' !== $reference->product || 'reception' !== $reference->type || 1 !== preg_match('/^[0-9a-f]{26}$/', $reference->id)) {
            return null;
        }

        $group = $this->groups->names()[0] ?? null;
        $reception = $this->store->get($reference->id);
        if (null === $group || null === $reception || !$this->access->can('view')) {
            return null;
        }

        return new ResolvedReference(
            $reference,
            $this->urls->generate(Routes::INBOUND_RECEPTION, ['group' => $group, 'id' => $reception->id]),
            \sprintf('Tollbooth · %s · %s', $reception->source, $reception->metadata['name'] ?? $reception->externalId ?? $reception->id),
        );
    }
}
