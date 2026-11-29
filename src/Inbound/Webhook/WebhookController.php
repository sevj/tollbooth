<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Webhook;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tollbooth\Core\Http\WebhookRequest;
use Tollbooth\Inbound\Channel;
use Tollbooth\Inbound\Receiver;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\Source;
use Tollbooth\Inbound\SourceRegistry;

/**
 * @internal
 */
final readonly class WebhookController
{
    private const array SECRET_HEADERS = ['authorization', 'cookie', 'proxy-authorization', 'x-api-key'];

    public function __construct(
        private SourceRegistry $sources,
        private WebhookVerification $verification,
        private Receiver $receiver,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function __invoke(Request $request, string $_tollbooth_source): Response
    {
        if (!$this->sources->has($_tollbooth_source) || Channel::Webhook !== $this->sources->get($_tollbooth_source)->channel) {
            return new JsonResponse(['error' => 'unknown source'], Response::HTTP_NOT_FOUND);
        }
        $source = $this->sources->get($_tollbooth_source);
        WebhookRequest::mark($request, $source->name, $source->partner, $source->verify['type']);
        $body = $request->getContent();
        $metadata = $this->metadata($source, $request);

        if (\strlen($body) > $source->maxBodySize) {
            $this->receiver->reject($source, \strlen($body), 'body too large', $metadata);
            WebhookRequest::refuse($request, 'body too large');

            return new JsonResponse(['error' => 'body too large'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $refusal = $this->verification->refusal($source, $request, ($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp());
        if (null !== $refusal) {
            $this->receiver->reject($source, \strlen($body), $refusal, $metadata);
            WebhookRequest::refuse($request, $refusal);

            return new JsonResponse(['error' => 'verification failed'], 'address not allowed' === $refusal ? Response::HTTP_FORBIDDEN : Response::HTTP_UNAUTHORIZED);
        }

        $reception = $this->receiver->receive(
            $source,
            $body,
            $this->externalId($source, $request, $body),
            $request->headers->get('Content-Type'),
            $metadata,
            'none' === $source->verify['type'] ? null : $source->verify['type'].' ok',
        );

        $duplicate = ReceptionState::Duplicate === $reception->state;

        return new JsonResponse(['reception' => $reception->id, 'duplicate' => $duplicate], $duplicate ? Response::HTTP_OK : Response::HTTP_ACCEPTED);
    }

    private function externalId(Source $source, Request $request, string $body): ?string
    {
        if (null === $source->eventId) {
            return null;
        }
        if (str_starts_with($source->eventId, 'header:')) {
            $value = $request->headers->get(substr($source->eventId, 7));

            return null === $value || '' === $value ? null : mb_substr($value, 0, 255);
        }

        try {
            $value = json_decode($body, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        foreach (explode('.', $source->eventId) as $key) {
            if (!\is_array($value) || !\array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return \is_scalar($value) && '' !== (string) $value ? mb_substr((string) $value, 0, 255) : null;
    }

    /**
     * @return array<string, string>
     */
    private function metadata(Source $source, Request $request): array
    {
        $hidden = self::SECRET_HEADERS;
        if (null !== $source->verify['header']) {
            $hidden[] = strtolower($source->verify['header']);
        }

        $metadata = ['method' => $request->getMethod(), 'ip' => (string) $request->getClientIp()];
        foreach ($request->headers->all() as $name => $values) {
            $metadata['header.'.$name] = \in_array(strtolower((string) $name), $hidden, true) ? '[redacted]' : implode(', ', array_map(strval(...), $values));
        }

        return $metadata;
    }
}
