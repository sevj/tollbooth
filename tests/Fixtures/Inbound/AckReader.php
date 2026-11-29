<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Switchyard\Contracts\Outcome\OutcomeStatus;
use Tollbooth\Inbound\Outcome\OutcomeDraft;
use Tollbooth\Inbound\Outcome\OutcomeReaderInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * "order;status;reason" lines: OK, or REJECTED with the partner's reason.
 */
final class AckReader implements OutcomeReaderInterface
{
    public function read(Reception $reception, ReceptionContent $content, OutcomeDraft $draft): iterable
    {
        foreach (\array_slice(explode("\n", trim($content->contents())), 1) as $line) {
            $fields = explode(';', $line);
            if (3 !== \count($fields)) {
                throw new UnreadableReception('Not an ack line: '.$line);
            }
            [$order, $status, $reason] = $fields;

            yield 'OK' === $status
                ? $draft->outcome(OutcomeStatus::Succeeded, item: $order)
                : $draft->outcome(OutcomeStatus::Failed, item: $order, reason: $reason, code: $status, permanent: true);
        }
    }
}
