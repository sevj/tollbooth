<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Tollbooth\Auth\AccessListener;
use Tollbooth\Auth\Consumer;
use Tollbooth\Core\Http\EndpointRequest;
use Tollbooth\Core\Http\TimingListener;
use Tollbooth\Core\Http\WebhookRequest;

/**
 * @internal
 */
final readonly class CollectorListener
{
    public function __construct(
        private CallRecorderInterface $recorder,
        private ?AutoRollup $rollup = null,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $webhook = WebhookRequest::of($request);
        if (null === $webhook && !EndpointRequest::isEndpoint($request)) {
            return;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        try {
            $occurredAt = (int) $now->format('Uv');
            $this->recorder->record(null === $webhook ? $this->call($request, $event->getResponse(), $occurredAt) : $this->webhookCall($request, $event->getResponse(), $occurredAt, $webhook));
        } catch (\Throwable $exception) {
            $this->logger?->error('Tollbooth could not record an API call: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);

            return;
        }

        try {
            $this->rollup?->maybeRun($now->getTimestamp());
        } catch (\Throwable $exception) {
            $this->logger?->error('Tollbooth could not aggregate the recorded calls: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }

    private function call(Request $request, Response $response, int $occurredAt): CallRecord
    {
        $consumer = $request->attributes->get(AccessListener::CONSUMER_ATTRIBUTE);
        $consumer = $consumer instanceof Consumer ? $consumer : null;
        $ip = $request->getClientIp();

        return new CallRecord(
            id: CallIdListener::callId($request) ?? CallRecord::newId($occurredAt),
            occurredAt: $occurredAt,
            endpoint: EndpointRequest::routeName($request),
            group: EndpointRequest::group($request),
            method: $request->getMethod(),
            path: $request->getPathInfo(),
            status: $response->getStatusCode(),
            duration: $this->duration($request),
            consumerId: $consumer->id ?? 'ip:'.($ip ?? 'unknown'),
            consumerName: $consumer->name ?? 'ip:'.($ip ?? 'unknown'),
            authMethod: $consumer?->method->value ?? 'none',
            ip: $ip,
            responseSize: match (true) {
                $response instanceof BinaryFileResponse => $response->getFile()->getSize() ?: null,
                $response instanceof StreamedResponse => null,
                default => \strlen((string) $response->getContent()),
            },
            error: $response->getStatusCode() >= 400 ? EndpointRequest::error($request) : null,
            steps: EndpointRequest::timings($request),
            limiters: RateLimitHeaders::parse($response->headers->get('RateLimit-Policy'), $response->headers->get('RateLimit')),
        );
    }

    /**
     * A call to a webhook source: the source is its endpoint, the partner its consumer.
     *
     * @param array{source: string, partner: string, verification: string, refusal: ?string} $webhook
     */
    private function webhookCall(Request $request, Response $response, int $occurredAt, array $webhook): CallRecord
    {
        return new CallRecord(
            id: CallRecord::newId($occurredAt),
            occurredAt: $occurredAt,
            endpoint: $webhook['source'],
            group: CallRecord::WEBHOOKS,
            method: $request->getMethod(),
            path: $request->getPathInfo(),
            status: $response->getStatusCode(),
            duration: $this->duration($request),
            consumerId: 'partner:'.$webhook['partner'],
            consumerName: $webhook['partner'],
            authMethod: $webhook['verification'],
            ip: $request->getClientIp(),
            responseSize: \strlen((string) $response->getContent()),
            error: $webhook['refusal'],
        );
    }

    private function duration(Request $request): float
    {
        $start = $request->server->get('REQUEST_TIME_FLOAT');
        $start = is_numeric($start) ? (float) $start : null;
        $end = EndpointRequest::markedAt($request, TimingListener::DONE) ?? microtime(true);

        return null === $start ? 0.0 : round(max(0.0, $end - $start) * 1000, 3);
    }
}
