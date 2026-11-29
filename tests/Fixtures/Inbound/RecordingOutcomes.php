<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Switchyard\Contracts\Outcome\DeferredOutcome;

/**
 * Listens for DeferredOutcome events, as Signalbox would.
 */
final class RecordingOutcomes
{
    /**
     * @var list<DeferredOutcome>
     */
    public static array $outcomes = [];

    public function __invoke(DeferredOutcome $outcome): void
    {
        self::$outcomes[] = $outcome;
    }
}
