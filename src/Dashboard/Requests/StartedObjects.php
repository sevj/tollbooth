<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Requests;

use Psr\Log\LoggerInterface;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Tollbooth\Monitoring\CallRecord;

/**
 * What the other Switchyard products started because of an API call (the Fluxx runs its handler launched),
 * as links through the resolvers the installed products register. Without switchyard-contracts, or when no
 * product answers, a call started nothing that can be shown.
 *
 * @internal
 */
final readonly class StartedObjects
{
    private const int LIMIT = 20;

    /**
     * @param iterable<object> $providers
     * @param iterable<object> $resolvers
     */
    public function __construct(
        private iterable $providers = [],
        private iterable $resolvers = [],
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return list<array{label: string, url: ?string}>
     */
    public function of(CallRecord $call): array
    {
        return $this->by('call', $call->id);
    }

    /**
     * What a Tollbooth object ("call", "reception") started in the other products.
     *
     * @return list<array{label: string, url: ?string}>
     */
    public function by(string $type, string $id): array
    {
        if (!class_exists(ObjectReference::class)) {
            return [];
        }

        $cause = new ObjectReference('tollbooth', $type, $id);
        $started = [];
        foreach ($this->providers as $provider) {
            if (!$provider instanceof CausedObjectsProviderInterface) {
                continue;
            }
            try {
                $references = $provider->causedBy($cause, self::LIMIT);
            } catch (\Throwable $exception) {
                $this->logger?->error('Tollbooth could not list what {cause} started: {message}', ['cause' => (string) $cause, 'message' => $exception->getMessage(), 'exception' => $exception]);
                continue;
            }
            foreach ($references as $reference) {
                $started[(string) $reference] ??= $this->link($reference);
            }
        }

        return \array_slice(array_values($started), 0, self::LIMIT);
    }

    /**
     * @return array{label: string, url: ?string}
     */
    private function link(ObjectReference $reference): array
    {
        foreach ($this->resolvers as $resolver) {
            if (!$resolver instanceof ObjectReferenceResolverInterface) {
                continue;
            }
            try {
                $resolved = $resolver->resolve($reference);
            } catch (\Throwable $exception) {
                $this->logger?->error('Tollbooth could not resolve {reference}: {message}', ['reference' => (string) $reference, 'message' => $exception->getMessage(), 'exception' => $exception]);
                continue;
            }
            if (null !== $resolved) {
                return ['label' => $resolved->label, 'url' => $resolved->url];
            }
        }

        return ['label' => (string) $reference, 'url' => null];
    }
}
