<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
final readonly class ReceptionQuery
{
    /**
     * @param list<ReceptionState> $states
     */
    public function __construct(
        public ?string $source = null,
        public array $states = [],
        public ?\DateTimeImmutable $since = null,
        public int $limit = 50,
    ) {
    }
}
