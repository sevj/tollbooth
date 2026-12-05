<?php

declare(strict_types=1);

namespace Tollbooth\Core\Attribute;

/**
 * The description of the documentation comes from $description, or else from the "@param" line of __invoke().
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final readonly class Query
{
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
    ) {
    }
}
