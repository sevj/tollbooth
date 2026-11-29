<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Tollbooth\Inbound\Messenger\HandleReception;

/**
 * A handler failing on a synchronous bus is already recorded on the reception: the partner still
 * gets its 2xx, or it would send the same item again.
 *
 * @internal
 */
final readonly class ReceptionDispatcher
{
    public function __construct(
        private ContainerInterface $handling,
        private ?MessageBusInterface $bus = null,
    ) {
    }

    public function dispatch(HandleReception $message): void
    {
        if (null !== $this->bus) {
            try {
                $this->bus->dispatch($message);
            } catch (HandlerFailedException) {
            }

            return;
        }

        $handling = $this->handling->get(ReceptionHandling::class);
        \assert($handling instanceof ReceptionHandling);
        $handling->handle($message->receptionId, $message->replay, $message->operator);
    }
}
