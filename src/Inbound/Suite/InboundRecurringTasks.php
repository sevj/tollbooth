<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Suite;

use Switchyard\Contracts\Schedule\RecurringTask;
use Switchyard\Contracts\Schedule\RecurringTaskProviderInterface;
use Tollbooth\Inbound\SourceRegistry;

/**
 * @internal
 */
final readonly class InboundRecurringTasks implements RecurringTaskProviderInterface
{
    public function __construct(
        private SourceRegistry $sources,
    ) {
    }

    public function recurringTasks(): array
    {
        $tasks = [];
        foreach ($this->sources->all() as $source) {
            if ($source->isPolled()) {
                $tasks[] = new RecurringTask(
                    'tollbooth.inbound_poll.'.$source->name,
                    \sprintf('Poll inbound source %s', $source->name),
                    'tollbooth:inbound:poll '.$source->name,
                    $source->pollEvery,
                    description: \sprintf('Reads the %s waiting at %s.', 'mailbox' === $source->channel->value ? 'mails' : 'files', $source->partner),
                );
            }
        }
        $tasks[] = new RecurringTask('tollbooth.inbound_resume', 'Resume held inbound receptions', 'tollbooth:inbound:resume', '* * * * *', description: 'Handles again the receptions held by a "try again later" (a run already going on the same object) once their time has come.');
        $tasks[] = new RecurringTask('tollbooth.inbound_prune', 'Prune inbound receptions', 'tollbooth:inbound:prune', '0 4 * * *', description: 'Deletes the inbound contents and receptions past their retention.');

        return $tasks;
    }
}
