<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

final readonly class PollState
{
    public function __construct(
        public string $source,
        public \DateTimeImmutable $polledAt,
        public int $found,
        public int $received,
        public ?string $error = null,
        public ?\DateTimeImmutable $lastSuccessAt = null,
    ) {
    }
}
