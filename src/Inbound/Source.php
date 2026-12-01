<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 *
 * @phpstan-type VerifyConfig array{type: string, header: ?string, secret: ?string, algorithm: string, encoding: string, prefix: string, scheme: string, tolerance: int, service: ?string, allowed_ips: list<string>}
 * @phpstan-type SourceConfig array{channel: string, partner: ?string, path: ?string, storage: ?string, pattern: string, recursive: bool, stable_for: string, after: array{action: string, move_to: ?string}, poll_every: string, expect: array{every: ?string, schedule: ?string, grace: string, timezone: string}, credentials_expire_at: ?string, mailbox: array{dsn: ?string, folder: string}, from: list<string>, subject: ?string, attachments: ?string, verify: VerifyConfig, event_id: ?string, max_body_size: int, handler: ?string, workflow: ?string, retention: array{content: ?string, receptions: ?string}, deduplicate: array{by: string, within: ?string}, contents: string, max_hold: string, pull: bool, outcomes: array{enabled: bool, kind: ?string, reference: ?string, status: string, reader: ?string}}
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
        public ?string $storage = null,
        public string $pattern = '*',
        public bool $recursive = false,
        public int $stableFor = 60,
        public string $afterAction = 'leave',
        public ?string $moveTo = null,
        public string $pollEvery = '5 minutes',
        public ?string $mailboxDsn = null,
        public string $folder = 'INBOX',
        /** @var list<string> */
        public array $fromPatterns = [],
        public ?string $subjectPattern = null,
        public ?string $attachmentPattern = null,
        public ?int $expectEvery = null,
        public ?string $expectSchedule = null,
        public int $expectGrace = 1800,
        public string $timezone = 'UTC',
        public ?\DateTimeImmutable $credentialsExpireAt = null,
        /** @var array{kind: ?string, reference: ?string, status: string, reader: ?string}|null */
        public ?array $outcomes = null,
        /** Its receptions wait to be read in batches through the reception feed (a Fluxx step) instead of being handled one by one. */
        public bool $pull = false,
        /** What makes a reception a duplicate of an earlier one: either, external_id, content or none. */
        public string $deduplicateBy = 'either',
        /** Seconds: only the receptions of that last period count; null for the whole retention. */
        public ?int $deduplicateWithin = null,
        /** Seconds a held reception may wait before it fails. */
        public int $maxHold = 3600,
        /** Where its raw contents are kept: filesystem or database. */
        public string $contents = 'filesystem',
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
            null === $config['retention']['content'] ? $contentRetention : Duration::seconds($config['retention']['content']),
            null === $config['retention']['receptions'] ? $receptionRetention : Duration::seconds($config['retention']['receptions']),
            $config['storage'],
            $config['pattern'],
            $config['recursive'],
            Duration::seconds($config['stable_for']),
            $config['after']['action'],
            $config['after']['move_to'],
            $config['poll_every'],
            $config['mailbox']['dsn'],
            $config['mailbox']['folder'],
            $config['from'],
            $config['subject'],
            $config['attachments'],
            null === $config['expect']['every'] ? null : Duration::seconds($config['expect']['every']),
            $config['expect']['schedule'],
            Duration::seconds($config['expect']['grace']),
            $config['expect']['timezone'],
            null === $config['credentials_expire_at'] ? null : new \DateTimeImmutable($config['credentials_expire_at'], new \DateTimeZone('UTC')),
            $config['outcomes']['enabled'] ? [
                'kind' => $config['outcomes']['kind'] ?? ('files' === $config['channel'] ? 'file' : null),
                'reference' => $config['outcomes']['reference'],
                'status' => $config['outcomes']['status'],
                'reader' => $config['outcomes']['reader'],
            ] : null,
            $config['pull'],
            $config['deduplicate']['by'],
            null === $config['deduplicate']['within'] ? null : Duration::seconds($config['deduplicate']['within']),
            Duration::seconds($config['max_hold']),
            $config['contents'],
        );
    }

    public function isPolled(): bool
    {
        return Channel::Webhook !== $this->channel;
    }
}
