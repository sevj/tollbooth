<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Expectation;

/**
 * @internal
 */
final readonly class ExpectationState
{
    /**
     * @param string                    $key        what happened, for a translation: "every.late", "schedule.on_time"…
     * @param array<string, int|string> $parameters
     */
    public function __construct(
        public ExpectationStatus $status,
        public string $summary,
        public ?\DateTimeImmutable $dueAt = null,
        public ?\DateTimeImmutable $lastReceivedAt = null,
        public string $key = 'none',
        public array $parameters = [],
    ) {
    }
}
