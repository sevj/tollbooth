<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Messenger;

final readonly class HandleReception
{
    public function __construct(
        public string $receptionId,
        public bool $replay = false,
        public ?string $operator = null,
    ) {
    }
}
