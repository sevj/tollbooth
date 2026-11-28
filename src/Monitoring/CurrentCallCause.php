<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Answers "tollbooth:call:{id}" while Tollbooth serves an API call, so a Fluxx workflow the endpoint starts
 * is linked to that call. Outside an API call (console, workers, other pages) it is not the cause.
 *
 * @internal
 */
final readonly class CurrentCallCause implements CurrentCauseProviderInterface
{
    public function __construct(
        private RequestStack $requests,
    ) {
    }

    public function currentCause(): ?ObjectReference
    {
        $request = $this->requests->getMainRequest();
        $id = null === $request ? null : CallIdListener::callId($request);

        return null === $id ? null : new ObjectReference('tollbooth', 'call', $id);
    }
}
