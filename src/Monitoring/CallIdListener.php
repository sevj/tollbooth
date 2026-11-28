<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Tollbooth\Core\Http\EndpointRequest;

/**
 * Gives an API call its id as soon as the request is known to be one of Tollbooth's endpoints, so what the
 * handler starts can point at the call before it is recorded.
 *
 * @internal
 */
final readonly class CallIdListener
{
    public const string ATTRIBUTE = '_tollbooth_call_id';

    public function __construct(
        private ?ClockInterface $clock = null,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !EndpointRequest::isEndpoint($request) || $request->attributes->has(self::ATTRIBUTE)) {
            return;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $request->attributes->set(self::ATTRIBUTE, CallRecord::newId((int) $now->format('Uv')));
    }

    public static function callId(Request $request): ?string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);

        return \is_string($id) && '' !== $id ? $id : null;
    }
}
