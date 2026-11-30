<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Home;

use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Inbound\InboundBoard;
use Tollbooth\Dashboard\Map\Thresholds;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Stats;

/**
 * Reads what Tollbooth's home page says: the endpoints failing today and the inbound sources in trouble; else the
 * last call or reception that came in.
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

    public function __construct(
        private GroupCatalog $groups,
        private Thresholds $thresholds,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?CallReaderInterface $calls = null,
        private ?InboundBoard $inbound = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function current(): HomeStatusView
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $rows = $this->inbound?->rows() ?? [];

        $problems = [...$this->failingEndpoints($now), ...$this->troubledSources($rows, $now)];
        $latest = [] === $problems ? array_values(array_filter([$this->lastCall(), $this->lastReception($rows)])) : [];

        return HomeStatusView::of($problems, $latest, [] !== $this->groups->names(), [] !== $rows);
    }

    /**
     * The endpoints whose error rate is over the threshold today, with their last error.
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
            if (!$this->thresholds->failing($stats) || !$this->groups->has($stats->label)) {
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
     * The last call of an endpoint that ended in error today, client or server: both count in its error rate.
     *
     * @param int $today the start of the day, in seconds
     */
    private function lastError(Stats $stats, int $today): ?CallRecord
    {
        $last = null;
        foreach ([5, 4] as $class) {
            $call = $this->calls?->recent(new CallQuery(endpoint: $stats->key, group: $stats->label, statusClass: $class, since: $today * 1000, limit: 1))[0] ?? null;
            if (null !== $call && (null === $last || $call->occurredAt > $last->occurredAt)) {
                $last = $call;
            }
        }

        return $last;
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
     * The last call any API received.
     */
    private function lastCall(): ?HomeLastView
    {
        if (null === $this->calls) {
            return null;
        }

        $last = null;
        foreach ($this->groups->names() as $group) {
            $call = $this->calls->recent(new CallQuery(group: $group, limit: 1))[0] ?? null;
            if (null !== $call && (null === $last || $call->occurredAt > $last->occurredAt)) {
                $last = $call;
            }
        }

        return null === $last ? null : new HomeLastView(
            HomeLastView::CALL,
            $last->method.' '.$last->path,
            self::at($last),
            $this->urls->generate(Routes::REQUESTS, ['group' => $last->group, 'call' => $last->id]),
        );
    }

    /**
     * The last reception of any inbound source.
     *
     * @param list<array{source: \Tollbooth\Inbound\Source, last: ?\DateTimeImmutable}> $rows
     */
    private function lastReception(array $rows): ?HomeLastView
    {
        $source = null;
        $at = null;
        foreach ($rows as $row) {
            if (null !== $row['last'] && (null === $at || $row['last'] > $at)) {
                $source = $row['source']->name;
                $at = $row['last'];
            }
        }

        return null === $source || null === $at ? null : new HomeLastView(
            HomeLastView::RECEPTION,
            $source,
            $at,
            $this->urls->generate(Routes::INBOUND_SOURCE, ['source' => $source]),
        );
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
