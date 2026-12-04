<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Health;

use Tollbooth\Inbound\Expectation\ExpectationState;
use Tollbooth\Inbound\PollState;

/**
 * What a source's check and its row on the screens both read.
 *
 * @internal
 */
final readonly class SourceFacts
{
    /**
     * @param array<string, int> $lastDay the receptions of the last 24 hours, by state
     */
    public function __construct(
        public ExpectationState $expectation,
        public array $lastDay,
        public ?PollState $poll,
    ) {
    }
}
