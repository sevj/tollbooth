<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
final readonly class Attempt
{
    public function __construct(
        public string $receptionId,
        public \DateTimeImmutable $startedAt,
        public int $durationMs,
        public ReceptionState $outcome,
        public ?string $error = null,
        public bool $replay = false,
        public ?string $operator = null,
    ) {
    }
}
