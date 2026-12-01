<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * One item a source received: a webhook event, a file, a mail.
 */
final readonly class Reception
{
    /**
     * @param array<string, string> $metadata headers without secrets, file path, sender…
     */
    public function __construct(
        public string $id,
        public string $source,
        public Channel $channel,
        public ReceptionState $state,
        public \DateTimeImmutable $receivedAt,
        public ?string $externalId,
        public string $fingerprint,
        public int $size,
        public ?string $contentType,
        public ?string $contentPath,
        public array $metadata = [],
        public ?string $verification = null,
        public ?string $error = null,
        public int $attempts = 0,
        public ?\DateTimeImmutable $handledAt = null,
        public ?string $duplicateOf = null,
        public ?string $started = null,
        public ?string $claimedBy = null,
        public ?\DateTimeImmutable $leaseUntil = null,
        /** A held reception: when it is handled again, why, and since when it waits (kept across holds). */
        public ?\DateTimeImmutable $heldUntil = null,
        public ?\DateTimeImmutable $heldSince = null,
        public ?string $heldReason = null,
    ) {
    }

    /**
     * Taken by a consumer of a pull source until $until.
     */
    public function claimed(string $by, \DateTimeImmutable $until): self
    {
        return new self(
            $this->id, $this->source, $this->channel, ReceptionState::Claimed, $this->receivedAt, $this->externalId,
            $this->fingerprint, $this->size, $this->contentType, $this->contentPath, $this->metadata, $this->verification,
            $this->error, $this->attempts, $this->handledAt, $this->duplicateOf, $this->started, $by, $until,
        );
    }

    public function withState(ReceptionState $state, ?string $error = null, ?\DateTimeImmutable $handledAt = null): self
    {
        return new self(
            $this->id,
            $this->source,
            $this->channel,
            $state,
            $this->receivedAt,
            $this->externalId,
            $this->fingerprint,
            $this->size,
            $this->contentType,
            $this->contentPath,
            $this->metadata,
            $this->verification,
            $error,
            $this->attempts,
            $handledAt ?? $this->handledAt,
            $this->duplicateOf,
            $this->started,
            ReceptionState::Claimed === $state ? $this->claimedBy : null,
            ReceptionState::Claimed === $state ? $this->leaseUntil : null,
        );
    }
}
