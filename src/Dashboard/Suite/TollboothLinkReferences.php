<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Inbound\SourceRegistry;

/**
 * The ends of Tollbooth's links: "tollbooth:source:<name>" and "tollbooth:api:<group>". They come from the
 * configuration, so they resolve without asking who is looking: the page they lead to checks access, and
 * switchyard:links:check resolves them from the console.
 *
 * @internal
 */
final readonly class TollboothLinkReferences implements ObjectReferenceResolverInterface
{
    /**
     * @param list<string> $groups
     */
    public function __construct(
        private array $groups,
        private UrlGeneratorInterface $urls,
        private ?SourceRegistry $sources = null,
    ) {
    }

    public function resolve(ObjectReference $reference): ?ResolvedReference
    {
        if ('tollbooth' !== $reference->product) {
            return null;
        }

        return match ($reference->type) {
            'source' => null !== $this->sources && $this->sources->has($reference->id)
                ? new ResolvedReference($reference, $this->urls->generate(Routes::INBOUND_SOURCE, ['source' => $reference->id]), 'Tollbooth · '.$reference->id)
                : null,
            'api' => \in_array($reference->id, $this->groups, true)
                ? new ResolvedReference($reference, $this->urls->generate(Routes::MAP, ['group' => $reference->id]), 'Tollbooth · API '.$reference->id)
                : null,
            default => null,
        };
    }
}
