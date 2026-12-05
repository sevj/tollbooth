<?php

declare(strict_types=1);

namespace Tollbooth\Core\Attribute;

/**
 * The summary and the description of the documentation come from these arguments, or else from the class docblock:
 * its first paragraph is the summary, the rest the description (CommonMark).
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Endpoint
{
    public function __construct(
        public string $method,
        public string $path,
        public int $status = 200,
        public ?string $name = null,
        public ?string $group = null,
        public ?string $summary = null,
        public ?string $description = null,
    ) {
    }
}
