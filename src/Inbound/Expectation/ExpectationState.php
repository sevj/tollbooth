<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Expectation;

/**
 * @internal
 */
final readonly class ExpectationState
{
    public function __construct(
        public ExpectationStatus $status,
        public string $summary,
        public ?\DateTimeImmutable $dueAt = null,
        public ?\DateTimeImmutable $lastReceivedAt = null,
    ) {
    }
}
