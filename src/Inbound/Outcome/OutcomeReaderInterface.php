<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Outcome;

use Switchyard\Contracts\Outcome\DeferredOutcome;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * Reads the outcomes a reception carries: one per line of an acknowledgement file, one per recipient of a
 * delivery report. Build each with the draft, which knows the partner, the send's reference and the evidence.
 *
 * Throw {@see UnreadableReception} when the content cannot be read: the reception is quarantined.
 */
interface OutcomeReaderInterface
{
    /**
     * @return iterable<DeferredOutcome>
     */
    public function read(Reception $reception, ReceptionContent $content, OutcomeDraft $draft): iterable;
}
