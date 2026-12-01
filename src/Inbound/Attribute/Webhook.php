<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Attribute;

/**
 * Declares a webhook source on the class that handles it, as #[Endpoint] declares an API endpoint. The class
 * implements Tollbooth\Inbound\InboundHandlerInterface and is an autoconfigured service. Each argument is the
 * key of the same name under tollbooth.inbound.sources, with the same defaults and the same checks; values may
 * hold %env()% placeholders, resolved when the sources are read.
 *
 *     #[Webhook('/hooks/payments', partner: 'paybox', eventId: 'id', expect: '10 minutes',
 *         verify: ['type' => 'hmac', 'header' => 'Pay-Signature', 'secret' => '%env(PAYMENTS_WEBHOOK_SECRET)%'])]
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Webhook
{
    /**
     * @param string|null                                                                             $name        source name; the short class name in snake_case without its "Handler" suffix when null
     * @param string|array<string, mixed>|null                                                        $verify      "hmac", "provider" or "none", or the verify map of the configuration
     * @param string|array{every?: string, schedule?: string, grace?: string, timezone?: string}|null $expect      "10 minutes" (at least one reception in every such period), or the expect map
     * @param array{content?: string, receptions?: string}|null                                       $retention
     * @param array<string, mixed>|null                                                               $outcomes    the outcomes map of the configuration
     * @param array{by?: string, within?: string}|null                                                $deduplicate which earlier receptions make a new one a duplicate
     * @param string|null                                                                             $maxHold     how long a held reception may wait before it fails ("1 hour")
     * @param string|null                                                                             $contents    where the raw contents are kept: "filesystem" or "database"
     */
    public function __construct(
        public string $path,
        public ?string $name = null,
        public ?string $partner = null,
        public string|array|null $verify = null,
        public ?string $eventId = null,
        public string|array|null $expect = null,
        public ?int $maxBodySize = null,
        public ?array $retention = null,
        public ?array $outcomes = null,
        public bool $pull = false,
        public ?array $deduplicate = null,
        public ?string $maxHold = null,
        public ?string $contents = null,
    ) {
    }

    /**
     * The source as tollbooth.inbound.sources would declare it, before defaults.
     *
     * @return array<string, mixed>
     */
    public function source(string $handler): array
    {
        return array_filter([
            'channel' => 'webhook',
            'path' => $this->path,
            'partner' => $this->partner,
            'verify' => $this->verify,
            'event_id' => $this->eventId,
            'expect' => \is_string($this->expect) ? ['every' => $this->expect] : $this->expect,
            'max_body_size' => $this->maxBodySize,
            'retention' => $this->retention,
            'outcomes' => $this->outcomes,
            'deduplicate' => $this->deduplicate,
            'max_hold' => $this->maxHold,
            'contents' => $this->contents,
            'pull' => $this->pull ?: null,
            'handler' => $this->pull ? null : $handler,
        ], static fn (mixed $value): bool => null !== $value);
    }

    /**
     * @param string $class a class name
     */
    public function nameFor(string $class): string
    {
        if (null !== $this->name) {
            return $this->name;
        }
        $short = (string) preg_replace('/Handler$/', '', substr($class, (int) strrpos('\\'.$class, '\\')));

        return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $short));
    }
}
