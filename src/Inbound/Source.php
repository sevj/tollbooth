<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 *
 * @phpstan-type VerifyConfig array{type: string, header: ?string, secret: ?string, algorithm: string, encoding: string, prefix: string, scheme: string, tolerance: int, service: ?string, allowed_ips: list<string>}
 * @phpstan-type SourceConfig array{channel: string, partner: ?string, path: ?string, verify: VerifyConfig, event_id: ?string, max_body_size: int, handler: ?string, workflow: ?string, retention: array{content: ?string, receptions: ?string}}
 */
final readonly class Source
{
    /**
     * @param VerifyConfig $verify
     */
    public function __construct(
        public string $name,
        public Channel $channel,
        public string $partner,
        public ?string $path,
        public array $verify,
        public ?string $eventId,
        public int $maxBodySize,
        public ?string $handler,
        public ?string $workflow,
        public int $contentRetention,
        public int $receptionRetention,
    ) {
    }

    /**
     * @param SourceConfig $config
     */
    public static function fromConfig(string $name, array $config, int $contentRetention, int $receptionRetention): self
    {
        return new self(
            $name,
            Channel::from($config['channel']),
            $config['partner'] ?? $name,
            $config['path'],
            $config['verify'],
            $config['event_id'],
            $config['max_body_size'],
            $config['handler'],
            $config['workflow'],
            null === $config['retention']['content'] ? $contentRetention : Retention::seconds($config['retention']['content']),
            null === $config['retention']['receptions'] ? $receptionRetention : Retention::seconds($config['retention']['receptions']),
        );
    }
}
