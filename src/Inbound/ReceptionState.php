<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

enum ReceptionState: string
{
    case Received = 'received';
    /** A pull source's reception taken by a consumer (a workflow run) until its lease ends. */
    case Claimed = 'claimed';
    case Handled = 'handled';
    case Failed = 'failed';
    /** Its handling said "try again later" (switchyard-contracts' RetryLaterFailure): handled again at its held_until. */
    case Held = 'held';
    case Quarantined = 'quarantined';
    case Duplicate = 'duplicate';
    case Rejected = 'rejected';

    public function canReplay(): bool
    {
        return \in_array($this, [self::Failed, self::Quarantined, self::Handled, self::Held], true);
    }
}
