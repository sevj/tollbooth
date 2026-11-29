<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Messenger;

use Tollbooth\Inbound\ReceptionHandling;

/**
 * @internal
 */
final readonly class HandleReceptionHandler
{
    public function __construct(
        private ReceptionHandling $handling,
    ) {
    }

    public function __invoke(HandleReception $message): void
    {
        $this->handling->handle($message->receptionId, $message->replay, $message->operator, rethrow: true);
    }
}
