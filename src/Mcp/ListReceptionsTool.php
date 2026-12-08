<?php

declare(strict_types=1);

namespace Tollbooth\Mcp;

use Switchyard\Kit\Mcp\AgentTool;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolFailure;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Kit\Mcp\AgentToolResult;
use Switchyard\Kit\Mcp\InputSchema;
use Switchyard\Kit\Mcp\Markdown;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\SourceRegistry;

/**
 * What partners sent outside the APIs, as the receptions screen lists it: never the content.
 *
 * @internal
 */
final readonly class ListReceptionsTool implements AgentToolInterface
{
    public function __construct(
        private ReceptionStoreInterface $receptions,
        private SourceRegistry $sources,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function definition(): AgentTool
    {
        return new AgentTool(
            'tollbooth_list_receptions',
            'Tollbooth receptions',
            'What partners sent outside the APIs (webhooks, files, mails), newest first: the source and its partner, the state (handled, failed, held, quarantined, duplicate, rejected…), the error of a failed one, the attempts, and the work it started in another product as a reference. Without a source, it starts with each source\'s counts over the window. Use it when an alert or a run points at a source (tollbooth:source:<name>) or a reception (tollbooth:reception:<id>). It never returns the content, its headers or the mail\'s subject and sender.',
            new InputSchema()
                ->string('source', 'Only this source\'s receptions, by its name or reference "tollbooth:source:<name>".')
                ->enum('state', array_map(static fn (ReceptionState $state): string => $state->value, ReceptionState::cases()), 'Only the receptions in this state.')
                ->boolean('problems_only', 'Only the failed, held, quarantined and rejected receptions. Default false.')
                ->period()
                ->limit(),
            'tollbooth',
        );
    }

    public function call(AgentToolArguments $arguments, AgentToolContext $context): AgentToolResult
    {
        $period = $arguments->period();
        $source = $arguments->string('source');
        if (null !== $source && str_starts_with($source, 'tollbooth:source:')) {
            $source = substr($source, \strlen('tollbooth:source:'));
        }
        if (null !== $source && !$this->sources->has($source)) {
            throw new AgentToolFailure(\sprintf('No source "%s". The sources: %s.', $source, implode(', ', array_map(static fn ($one): string => $one->name, $this->sources->all())) ?: 'none'));
        }
        $states = match (true) {
            null !== ReceptionState::tryFrom($arguments->string('state') ?? '') => [ReceptionState::from((string) $arguments->string('state'))],
            $arguments->boolean('problems_only') => [ReceptionState::Failed, ReceptionState::Held, ReceptionState::Quarantined, ReceptionState::Rejected],
            default => [],
        };

        $lines = [];
        $data = ['sources' => []];
        $since = $period->from;
        foreach (null === $source ? $this->sources->all() : [$this->sources->get($source)] as $one) {
            $counts = $this->receptions->counts($one->name, $since);
            $data['sources'][] = ['name' => $one->name, 'reference' => 'tollbooth:source:'.$one->name, 'channel' => $one->channel->value, 'partner' => $one->partner, 'workflow' => $one->workflow, 'counts' => $counts, 'last_received_at' => $this->receptions->lastReceivedAt($one->name)?->format(\DATE_ATOM)];
        }
        $lines[] = Markdown::table(['Source', 'Channel', 'Partner', 'Received in '.$period->label, 'Last received (UTC)'], array_map(fn (array $one): array => [
            Markdown::link($one['name'], $context->absolute($this->urls->generate(DashboardRouteProvider::INBOUND_SOURCE, ['source' => $one['name']]))),
            $one['channel'],
            Markdown::cell($one['partner']),
            Markdown::cell(self::counts($one['counts'])),
            null === $one['last_received_at'] ? 'never' : str_replace('T', ' ', substr($one['last_received_at'], 0, 16)),
        ], $data['sources']));

        $found = array_values(array_filter(
            $this->receptions->find(new ReceptionQuery($source, $states, $since, $arguments->limit())),
            static fn (Reception $reception): bool => $reception->receivedAt <= $period->to,
        ));
        $data['receptions'] = array_map(fn (Reception $reception): array => $this->reception($reception, $context), $found);
        $rows = array_map(fn (Reception $reception): array => [
            Markdown::link(substr($reception->id, 0, 12), $context->absolute($this->urls->generate(DashboardRouteProvider::INBOUND_RECEPTION, ['id' => $reception->id]))),
            Markdown::cell($reception->source),
            $reception->state->value,
            $reception->receivedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            (string) $reception->attempts,
            null === $reception->started ? '' : Markdown::reference($reception->started),
            Markdown::cell($reception->error ?? $reception->heldReason),
        ], $found);

        $text = implode("\n", $lines)."\n\n".([] === $rows
            ? \sprintf('No reception matches in %s.', $period->describe())
            : \sprintf("%d receptions, newest first.\n\n%s", \count($rows), Markdown::table(['Reception', 'Source', 'State', 'Received (UTC)', 'Attempts', 'Started', 'Error'], $rows)));

        return new AgentToolResult($text, $data);
    }

    /**
     * @param array<string, int> $counts by state
     */
    private static function counts(array $counts): string
    {
        $counts = array_filter($counts);
        if ([] === $counts) {
            return '0';
        }
        uksort($counts, static fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return implode(', ', array_map(static fn (string $state, int $count): string => $count.' '.$state, array_keys($counts), $counts));
    }

    /**
     * @return array<string, mixed>
     */
    private function reception(Reception $reception, AgentToolContext $context): array
    {
        return [
            'reference' => 'tollbooth:reception:'.$reception->id,
            'source' => $reception->source,
            'channel' => $reception->channel->value,
            'state' => $reception->state->value,
            'received_at' => $reception->receivedAt->format(\DATE_ATOM),
            'handled_at' => $reception->handledAt?->format(\DATE_ATOM),
            'external_id' => $reception->externalId,
            'size' => $reception->size,
            'attempts' => $reception->attempts,
            'error' => $reception->error,
            'held' => null === $reception->heldUntil ? null : ['until' => $reception->heldUntil->format(\DATE_ATOM), 'since' => $reception->heldSince?->format(\DATE_ATOM), 'reason' => $reception->heldReason],
            'duplicate_of' => $reception->duplicateOf,
            'started' => $reception->started,
            'url' => $context->absolute($this->urls->generate(DashboardRouteProvider::INBOUND_RECEPTION, ['id' => $reception->id])),
        ];
    }
}
