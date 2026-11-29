<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tollbooth\Inbound\Pruner;

/**
 * @internal
 */
#[AsCommand('tollbooth:inbound:prune', 'Delete the inbound contents and receptions older than their retention')]
final readonly class PruneCommand
{
    public function __construct(
        private Pruner $pruner,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $result = $this->pruner->prune();
        $io->success(\sprintf('%d content%s and %d reception%s deleted.', $result['contents'], 1 === $result['contents'] ? '' : 's', $result['receptions'], 1 === $result['receptions'] ? '' : 's'));

        return Command::SUCCESS;
    }
}
