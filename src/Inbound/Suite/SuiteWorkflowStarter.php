<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Suite;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Schedule\SchedulableTargetProviderInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\WorkflowStarterInterface;

/**
 * Starts a source's Fluxx workflow through the contracts Headway uses: the run's cause is the reception,
 * and its id is the run's "reception" parameter.
 *
 * @internal
 */
final readonly class SuiteWorkflowStarter implements WorkflowStarterInterface
{
    public const string PRODUCT = 'tollbooth';
    public const string RECEPTION = 'reception';

    /**
     * @param iterable<SchedulableTargetProviderInterface> $providers
     */
    public function __construct(
        private iterable $providers,
    ) {
    }

    public function start(string $workflow, Reception $reception): ?string
    {
        $target = str_contains($workflow, '.') ? $workflow : 'fluxx.workflow.'.$workflow;
        foreach ($this->providers as $provider) {
            foreach ($provider->targets() as $candidate) {
                if ($candidate->id !== $target) {
                    continue;
                }
                $started = $provider->start($target, [self::RECEPTION => $reception->id, 'source' => $reception->source], new ObjectReference(self::PRODUCT, self::RECEPTION, $reception->id));

                return null === $started ? null : (string) $started;
            }
        }

        throw new \LogicException(\sprintf('No installed product offers the workflow "%s" (target "%s").', $workflow, $target));
    }
}
