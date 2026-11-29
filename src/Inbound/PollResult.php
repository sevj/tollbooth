<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
final readonly class PollResult
{
    public function __construct(
        public int $found = 0,
        public int $received = 0,
        public int $duplicates = 0,
        public int $unstable = 0,
        public ?string $error = null,
        public bool $skipped = false,
    ) {
    }
}
