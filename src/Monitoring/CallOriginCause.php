<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Link\CurrentOriginProviderInterface;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Component\HttpFoundation\RequestStack;
use Tollbooth\Core\Routing\EndpointRouteLoader;

/**
 * CurrentCallCause, with the API the call is served by ("tollbooth:api:{group}"), registered instead of it when
 * switchyard-contracts has CurrentOriginProviderInterface: what the call causes then counts on that API's link, one
 * row per API rather than one per call.
 *
 * @internal
 */
final readonly class CallOriginCause implements CurrentCauseProviderInterface, CurrentOriginProviderInterface
{
    private CurrentCallCause $cause;

    public function __construct(private RequestStack $requests)
    {
        $this->cause = new CurrentCallCause($requests);
    }

    public function currentCause(): ?ObjectReference
    {
        return $this->cause->currentCause();
    }

    public function currentOrigin(): ?LinkEnd
    {
        $request = $this->requests->getMainRequest();
        if (null === $request || null === CallIdListener::callId($request)) {
            return null;
        }
        $group = $request->attributes->get(EndpointRouteLoader::GROUP_ATTRIBUTE);

        return \is_string($group) && '' !== $group ? LinkEnd::fromString('tollbooth:api:'.$group) : null;
    }
}
