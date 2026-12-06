<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Home;

use Psr\Clock\ClockInterface;
use Switchyard\Ui\Chart\DayPulse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Inbound\InboundBoard;
use Tollbooth\Dashboard\Map\Thresholds;
use Tollbooth\Dashboard\Traffic\TrafficPanel;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Stats;

/**
 * Reads Tollbooth's day for its home page: the endpoints failing today on the server side and the inbound sources
 * in trouble; the API calls of the day from the minutes already folded, and the receptions grouped by hour; the
 * last calls and receptions that came in.
 *
 * An inbound source is in trouble when one of its findings is critical, or when receptions failed or went to
 * quarantine and wait to be replayed. A key about to expire or a breaking change is not a failure: their screens
 * show them.
 *
 * @internal
 */
final readonly class HomeStatus
{
    private const int DETAIL_WIDTH = 120;

    /** How far back "Right now" looks for receptions, so a quiet morning still shows yesterday's. */
    private const string RECENT_WINDOW = '-7 days';

    public function __construct(
        private GroupCatalog $groups,
        private Thresholds $thresholds,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?CallReaderInterface $calls = null,
        private ?InboundBoard $inbound = null,
        private ?ClockInterface $clock = null,
        private ?ReceptionStoreInterface $receptions = null,
    ) {
    }

    public function current(): HomeStatusView
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $rows = $this->inbound?->rows() ?? [];
        $since = DayPulse::startOfDay($now);

        $calls = $this->callsPerHour($since, $now);
        $receptions = $this->receptions?->perHour($since) ?? [];
        $hours = $calls;
        foreach ($receptions as $hour => [$count, $failed]) {
            $hours[$hour] = [($hours[$hour][0] ?? 0) + $count, ($hours[$hour][1] ?? 0) + $failed];
        }

        return HomeStatusView::of(
            [...$this->failingEndpoints($now), ...$this->troubledSources($rows, $now)],
            DayPulse::fromUtcHours($now, $hours),
            DayPulse::fromUtcHours($now, $calls)->total(),
            DayPulse::fromUtcHours($now, $receptions)->total(),
            [] !== $this->groups->names(),
            [] !== $rows,
            [...$this->latestCalls(), ...$this->latestReceptions($now)],
            $this->links(),
        );
    }

    /**
     * The screens that list every call and every reception. The calls are listed per API: with more than one, the
     * list of the APIs leads to them.
     *
     * @return list<array{kind: string, url: string}>
     */
    private function links(): array
    {
        $links = [];
        $groups = $this->groups->names();
        if (null !== $this->calls && [] !== $groups) {
            $links[] = ['kind' => 'calls', 'url' => 1 === \count($groups) ? $this->urls->generate(Routes::REQUESTS, ['group' => $groups[0]]) : $this->urls->generate(Routes::APIS)];
        }
        if (null !== $this->receptions && null !== $this->inbound && [] !== $this->inbound->names()) {
            $links[] = ['kind' => 'receptions', 'url' => $this->urls->generate(Routes::INBOUND_RECEPTIONS)];
        }

        return $links;
    }

    /**
     * The API calls of the day by hour in UTC, the server errors as failures: read minute by minute from the
     * folded minutes, then the calls not yet folded.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function callsPerHour(\DateTimeImmutable $since, \DateTimeImmutable $now): array
    {
        $hours = [];
        foreach ($this->calls?->series($since->getTimestamp(), $now->getTimestamp() + 60) ?? [] as $minute => $stats) {
            $hour = gmdate('Y-m-d H', $minute);
            $hours[$hour] = [($hours[$hour][0] ?? 0) + $stats->calls, ($hours[$hour][1] ?? 0) + $stats->serverErrors];
        }

        return $hours;
    }

    /**
     * The endpoints whose server error rate is over the threshold today, with their last server error. Client
     * errors (401, 404, 422…) are the consumers' mistakes, not the API down: they do not count here, while the
     * map and the suite's card count them (Thresholds::failing).
     *
     * @return list<HomeProblemView>
     */
    private function failingEndpoints(\DateTimeImmutable $now): array
    {
        if (null === $this->calls) {
            return [];
        }

        $problems = [];
        $today = ConsumerDirectory::startOfDay($now->getTimestamp());
        foreach ($this->calls->totals($today, $now->getTimestamp() + 60, 'endpoint') as $stats) {
            if (!$this->thresholds->failingOnServer($stats) || !$this->groups->has($stats->label)) {
                continue;
            }
            $group = $stats->label;
            foreach ($this->groups->endpoints($group) as $endpoint) {
                if ($endpoint->routeName() !== $stats->key) {
                    continue;
                }
                $error = $this->lastError($stats, $today);
                $problems[] = new HomeProblemView(
                    $endpoint->method.' '.$this->groups->publicPath($endpoint),
                    null === $error ? null : $this->short(trim($error->status.' '.($error->error ?? ''))),
                    null === $error ? $now : self::at($error),
                    $this->urls->generate(Routes::ENDPOINT, ['group' => $group, 'name' => $endpoint->name]),
                    $this->urls->generate(Routes::ENDPOINTS, ['group' => $group, 'sort' => 'errors']),
                );
            }
        }

        return $problems;
    }

    /**
     * The last call of an endpoint that ended in a server error today.
     *
     * @param int $today the start of the day, in seconds
     */
    private function lastError(Stats $stats, int $today): ?CallRecord
    {
        return $this->calls?->recent(new CallQuery(endpoint: $stats->key, group: $stats->label, statusClass: 5, since: $today * 1000, limit: 1))[0] ?? null;
    }

    /**
     * @param list<array{source: \Tollbooth\Inbound\Source, findings: list<array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}>, last: ?\DateTimeImmutable, poll: ?\Tollbooth\Inbound\PollState}> $rows
     *
     * @return list<HomeProblemView>
     */
    private function troubledSources(array $rows, \DateTimeImmutable $now): array
    {
        $problems = [];
        foreach ($rows as $row) {
            foreach ($row['findings'] as $finding) {
                if (HealthStatus::Critical !== $finding['status'] && 'to_replay' !== $finding['key']) {
                    continue;
                }
                $at = match (true) {
                    'poll_failed' === $finding['key'] && null !== $row['poll'] => $row['poll']->polledAt,
                    'to_replay' === $finding['key'] => $this->inbound?->lastFailedAt($row['source']->name),
                    default => null,
                } ?? $row['last'] ?? $now;
                $problems[] = new HomeProblemView(
                    $row['source']->name,
                    $this->short($this->translator->trans('dashboard.inbound.finding.'.$finding['key'], $finding['parameters'], 'tollbooth')),
                    $at,
                    $this->urls->generate(Routes::INBOUND_SOURCE, ['source' => $row['source']->name]),
                    $this->urls->generate(Routes::INBOUND),
                );
                break;
            }
        }

        return $problems;
    }

    /**
     * The last calls any API received, in one query: a call names no group, so the webhooks' calls stay out.
     *
     * @return list<HomeRowView>
     */
    private function latestCalls(): array
    {
        return array_map(fn (CallRecord $call): HomeRowView => new HomeRowView(
            $call->method.' '.$call->path,
            $call->status.' · '.round($call->duration).' ms · '.$call->consumerName,
            self::at($call),
            $this->urls->generate(Routes::REQUESTS, ['group' => $call->group, 'call' => $call->id]),
            TrafficPanel::tone($call->status),
        ), $this->calls?->recent(new CallQuery(limit: HomeStatusView::LINES)) ?? []);
    }

    /**
     * The last receptions of every source, in one query.
     *
     * @return list<HomeRowView>
     */
    private function latestReceptions(\DateTimeImmutable $now): array
    {
        return array_map(fn (Reception $reception): HomeRowView => new HomeRowView(
            $reception->source,
            $this->translator->trans('dashboard.inbound.state.'.$reception->state->value, [], 'tollbooth').' · '.$this->translator->trans('dashboard.inbound.channel.'.$reception->channel->value, [], 'tollbooth'),
            $reception->receivedAt->setTimezone($now->getTimezone()),
            $this->urls->generate(Routes::INBOUND_RECEPTION, ['id' => $reception->id]),
            self::tone($reception->state),
        ), $this->receptions?->find(new ReceptionQuery(since: $now->modify(self::RECENT_WINDOW), limit: HomeStatusView::LINES)) ?? []);
    }

    /** The tones of the inbound screens' state badges. */
    private static function tone(ReceptionState $state): string
    {
        return match ($state) {
            ReceptionState::Handled => 'ok',
            ReceptionState::Received, ReceptionState::Claimed => 'running',
            ReceptionState::Held => 'waiting',
            ReceptionState::Quarantined => 'warning',
            ReceptionState::Failed, ReceptionState::Rejected => 'bad',
            ReceptionState::Duplicate => 'off',
        };
    }

    /** When a call came in: the record keeps milliseconds. */
    private static function at(CallRecord $call): \DateTimeImmutable
    {
        return (new \DateTimeImmutable())->setTimestamp(intdiv($call->occurredAt, 1000));
    }

    private function short(string $text): string
    {
        return mb_strimwidth($text, 0, self::DETAIL_WIDTH, '…');
    }
}
