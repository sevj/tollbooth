<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Command;

use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tollbooth\Inbound\Messenger\HandleReception;
use Tollbooth\Inbound\ReceptionDispatcher;
use Tollbooth\Inbound\ReceptionStoreInterface;

/**
 * @internal
 */
#[AsCommand('tollbooth:inbound:resume', 'Handle again the held inbound receptions whose time has come')]
final readonly class ResumeCommand
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private ReceptionDispatcher $dispatcher,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $due = $this->store->heldDue($this->clock?->now() ?? new \DateTimeImmutable());
        foreach ($due as $receptionId) {
            $this->dispatcher->dispatch(new HandleReception($receptionId));
        }
        $io->success(\sprintf('%d held reception%s handed to their handling.', \count($due), 1 === \count($due) ? '' : 's'));

        return Command::SUCCESS;
    }
}
