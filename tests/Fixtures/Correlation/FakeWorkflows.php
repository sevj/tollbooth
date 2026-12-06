<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Correlation;

use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Link\CurrentOriginProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Stands for Fluxx: every controller "starts a run", recorded with the cause the providers give at that moment.
 */
final class FakeWorkflows implements CausedObjectsProviderInterface, ObjectReferenceResolverInterface
{
    /**
     * @var list<?string>
     */
    public static array $causes = [];

    /**
     * The declared end the provider that gave each cause names, when it names one.
     *
     * @var list<?string>
     */
    public static array $origins = [];

    /**
     * @param iterable<CurrentCauseProviderInterface> $causeProviders
     */
    public function __construct(
        private readonly iterable $causeProviders,
    ) {
    }

    public function onController(ControllerEvent $event): void
    {
        $cause = null;
        $origin = null;
        foreach ($this->causeProviders as $provider) {
            $cause = $provider->currentCause();
            if (null !== $cause) {
                $origin = $provider instanceof CurrentOriginProviderInterface ? $provider->currentOrigin() : null;
                break;
            }
        }
        self::$causes[] = null === $cause ? null : (string) $cause;
        self::$origins[] = null === $origin ? null : (string) $origin;
    }

    public function causedBy(ObjectReference $cause, int $limit = 20): array
    {
        if (!\in_array((string) $cause, self::$causes, true)) {
            return [];
        }

        return [new ObjectReference('fluxx', 'run', 'run1'), new ObjectReference('kino', 'screening', 's1'), new ObjectReference('fluxx', 'run', 'run1')];
    }

    public function resolve(ObjectReference $reference): ?ResolvedReference
    {
        return 'fluxx:run:run1' === (string) $reference ? new ResolvedReference($reference, '/fluxx/runs/run1', 'fluxx run run1 · order_sync') : null;
    }
}
