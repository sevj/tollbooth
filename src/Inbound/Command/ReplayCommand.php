<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tollbooth\Inbound\ReceptionHandling;

/**
 * @internal
 */
#[AsCommand('tollbooth:inbound:replay', 'Handle a reception again from its kept original')]
final readonly class ReplayCommand
{
    public function __construct(
        private ReceptionHandling $handling,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The id of the reception')] string $reception,
    ): int {
        try {
            $result = $this->handling->handle($reception, replay: true, operator: 'console');
        } catch (\LogicException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
        if (null === $result) {
            $io->error(\sprintf('No reception %s.', $reception));

            return Command::FAILURE;
        }

        $message = \sprintf('Reception %s is now %s.', $result->id, $result->state->value);
        if (null !== $result->error) {
            $io->warning($message.' '.$result->error);

            return Command::FAILURE;
        }
        $io->success($message);

        return Command::SUCCESS;
    }
}
