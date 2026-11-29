<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * Handles the receptions of the sources that name it as their `handler`.
 *
 * Throw UnreadableReception to quarantine a reception whose content can't be read;
 * any other exception marks it failed, and it can be replayed.
 */
interface InboundHandlerInterface
{
    public const string TAG = 'tollbooth.inbound_handler';

    public function handle(Reception $reception, ReceptionContent $content): void;
}
