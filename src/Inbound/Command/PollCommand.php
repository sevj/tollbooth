<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\PollResult;

/**
 * @internal
 */
#[AsCommand('tollbooth:inbound:poll', 'Read the files and mails waiting at the polled inbound sources')]
final readonly class PollCommand
{
    public function __construct(
        private Polling $polling,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('One source; all polled sources when omitted')] ?string $source = null,
        #[Option('At most this many items per source and run')] int $limit = 100,
    ): int {
        try {
            $results = null === $source ? $this->polling->pollAll($limit) : [$source => $this->polling->poll($source, $limit)];
        } catch (\InvalidArgumentException|\OutOfBoundsException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ([] === $results) {
            $io->note('No polled inbound source is configured.');

            return Command::SUCCESS;
        }

        $failed = false;
        $io->table(['Source', 'Found', 'Received', 'Duplicates', 'Still written', 'Result'], array_map(
            static function (string $name, PollResult $result) use (&$failed): array {
                $failed = $failed || null !== $result->error;

                return [$name, $result->found, $result->received, $result->duplicates, $result->unstable, match (true) {
                    $result->skipped => 'skipped: another poll runs',
                    null !== $result->error => 'failed: '.$result->error,
                    default => 'ok',
                }];
            },
            array_keys($results),
            $results,
        ));

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
