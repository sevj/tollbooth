<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Switchyard\Kit\Reference\ReferencePreloaderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;

/**
 * Turns "tollbooth:call:{id}" into a link to the call on the requests screen, for the other Switchyard
 * products: the "Started by" of a Fluxx run an API call started. A call pruned by retention, or a reader
 * without the view level, gets no link.
 *
 * @internal
 */
final readonly class TollboothReferenceResolver implements ObjectReferenceResolverInterface, ReferencePreloaderInterface
{
    private const int PATH_LENGTH = 48;

    public function __construct(
        private ReferencedObjects $objects,
        private GroupCatalog $groups,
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
        if ('tollbooth' !== $reference->product || 'call' !== $reference->type || 1 !== preg_match('/^[0-9a-f]{12,40}$/', $reference->id)) {
            return null;
        }

        $call = $this->objects->call($reference->id);
        if (null === $call || !$this->groups->has($call->group) || !$this->access->can('view')) {
            return null;
        }

        $path = mb_strlen($call->path) > self::PATH_LENGTH ? mb_substr($call->path, 0, self::PATH_LENGTH - 1).'…' : $call->path;

        return new ResolvedReference(
            $reference,
            $this->urls->generate(Routes::REQUESTS, ['group' => $call->group, 'call' => $call->id]),
            \sprintf('Tollbooth · %s %s · %s', $call->method, $path, $call->consumerName),
        );
    }
}
