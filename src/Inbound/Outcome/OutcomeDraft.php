<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Outcome;

use Switchyard\Contracts\Outcome\DeferredOutcome;
use Switchyard\Contracts\Outcome\OutcomeKind;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Switchyard\Contracts\Reference\ObjectReference;
use Tollbooth\Inbound\UnreadableReception;

/**
 * What every outcome of one reception shares (partner, kind, evidence, and the send's reference when the
 * source config finds it), so a reader only says what is particular to each line.
 */
final readonly class OutcomeDraft
{
    /**
     * @internal built by Tollbooth for each reception
     */
    public function __construct(
        public string $partner,
        public ?string $reference,
        public ?OutcomeKind $kind,
        public ObjectReference $evidence,
    ) {
    }

    /**
     * @param string|null $reference this outcome's send, when it is not the reception's ($this->reference)
     *
     * @throws UnreadableReception when no reference is known for it
     */
    public function outcome(
        OutcomeStatus $status,
        ?string $item = null,
        ?string $reason = null,
        ?string $code = null,
        bool $permanent = false,
        ?\DateTimeImmutable $occurredAt = null,
        ?string $reference = null,
        ?string $recipient = null,
    ): DeferredOutcome {
        $reference = trim($reference ?? $this->reference ?? '');
        if ('' === $reference) {
            throw new UnreadableReception('No reference to the send this outcome answers: set outcomes.reference on the source, or pass one per outcome.');
        }

        return new DeferredOutcome(
            $this->partner,
            $reference,
            $status,
            permanent: $permanent && OutcomeStatus::Failed === $status,
            reason: null === $reason || '' === trim($reason) ? null : mb_substr(trim($reason), 0, 500),
            code: null === $code || '' === trim($code) ? null : trim($code),
            evidence: $this->evidence,
            occurredAt: $occurredAt,
            kind: $this->kind,
            item: null === $item || '' === trim($item) ? null : trim($item),
            recipient: $recipient,
        );
    }
}
