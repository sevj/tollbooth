<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Consumers;

use Psr\Clock\ClockInterface;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Core\Metadata\Limit;
use Tollbooth\Dashboard\Traffic\TrafficReader;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\ConsumerActivityInterface;
use Tollbooth\Monitoring\Stats;
use Tollbooth\RateLimit\Plans;

/**
 * @internal
 *
 * @phpstan-import-type LimitArray from Limit
 */
final class ConsumerDirectory
{
    /**
     * @var array<string, ApiKey>|null
     */
    private ?array $keys = null;

    public function __construct(
        private readonly CallReaderInterface $calls,
        private readonly ?ApiKeyProviderInterface $provider = null,
        private readonly ?Plans $plans = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @return list<array{name: string, limits: list<LimitArray>, keys: int, default: bool}>
     */
    public function plans(): array
    {
        $counts = [];
        foreach ($this->keys() as $key) {
            $plan = $key->plan ?? $this->defaultPlan();
            if (null !== $plan) {
                $counts[$plan] = ($counts[$plan] ?? 0) + 1;
            }
        }

        $plans = [];
        foreach ($this->plans?->all() ?? [] as $name => $limits) {
            $plans[] = ['name' => $name, 'limits' => $limits, 'keys' => $counts[$name] ?? 0, 'default' => $name === $this->defaultPlan()];
        }

        return $plans;
    }

    public function keyCount(): ?int
    {
        return $this->provider instanceof ListableApiKeyProviderInterface ? \count($this->keys()) : null;
    }

    /**
     * @return list<ConsumerRow>
     */
    public function rows(?string $group = null): array
    {
        $now = $this->now();
        $traffic = self::keyed($this->calls->totals($now - 86400, $now + 60, 'consumer', new CallQuery(group: $group)));
        $today = self::keyed($this->calls->totals(self::startOfDay($now), $now + 60, 'consumer'));

        $activity = null;
        if ($this->calls instanceof ConsumerActivityInterface) {
            $ids = array_values(array_unique(array_map(strval(...), [...array_keys($this->keys()), ...array_keys($traffic)])));
            $activity = [$this->calls->lastCalls($ids), $this->calls->minutePeaks($now - 86400, $now + 60)];
        }

        // For one API: the keys that open it, and whoever else called it (tokens, users, visitors). A key of
        // another API that knocked on this one was refused: it belongs to its own API's list.
        $rows = [];
        foreach ($this->keys() as $key) {
            if (null !== $group && $key->api !== $group) {
                continue;
            }
            $rows[$key->id] = $this->row($key->id, $key->name, $key, $traffic[$key->id] ?? null, $today, $activity);
        }

        $anonymous = [];
        foreach ($traffic as $id => $stats) {
            if (isset($rows[$id]) || isset($this->keys()[$id])) {
                continue;
            }
            if (str_starts_with($id, 'ip:')) {
                $anonymous[] = $stats;
                continue;
            }
            $rows[$id] = $this->row($id, $stats->label, null, $stats, $today, $activity);
        }

        if ([] !== $anonymous) {
            $plan = $this->anonymousPlan();
            $rows[ConsumerRow::ANONYMOUS] = new ConsumerRow(
                ConsumerRow::ANONYMOUS,
                'anonymous',
                null,
                $plan,
                TrafficReader::sum($anonymous, ConsumerRow::ANONYMOUS),
                members: \count($anonymous),
            );
        }

        $rows = array_values($rows);
        usort($rows, static fn (ConsumerRow $a, ConsumerRow $b): int => [$b->calls(), $a->name] <=> [$a->calls(), $b->name]);

        return $rows;
    }

    /**
     * The keys that open an API with their calls of the last 24 hours, busiest first: what the API's map lists,
     * without the last calls, peaks and quotas of rows().
     *
     * @return list<array{id: string, name: string, plan: ?string, calls: int}>
     */
    public function keysOf(string $group): array
    {
        $keys = array_filter($this->keys(), static fn (ApiKey $key): bool => $key->api === $group);
        if ([] === $keys) {
            return [];
        }

        $now = $this->now();
        // Only the keys: an API may have many more consumers (anonymous, JWT users) than keys.
        $traffic = self::keyed($this->calls instanceof ConsumerActivityInterface
            ? $this->calls->consumerTotals(array_map(strval(...), array_keys($keys)), $now - 86400, $now + 60, $group)
            : $this->calls->totals($now - 86400, $now + 60, 'consumer', new CallQuery(group: $group)));
        $rows = array_values(array_map(fn (ApiKey $key): array => [
            'id' => $key->id,
            'name' => $key->name,
            'plan' => $key->plan ?? $this->defaultPlan(),
            'calls' => ($traffic[$key->id] ?? null)->calls ?? 0,
        ], $keys));
        usort($rows, static fn (array $a, array $b): int => [$b['calls'], $a['name']] <=> [$a['calls'], $b['name']]);

        return $rows;
    }

    public function find(?string $group, string $id): ?ConsumerRow
    {
        $now = $this->now();
        $key = $this->keys()[$id] ?? null;
        $traffic = self::keyed($this->calls->totals($now - 86400, $now + 60, 'consumer', new CallQuery(group: $group, consumerId: $id)));
        $name = $key->name ?? $traffic[$id]->label ?? null;
        if (null === $name) {
            $name = ($this->calls->recent(new CallQuery(consumerId: $id, since: ($now - 30 * 86400) * 1000, limit: 1))[0] ?? null)?->consumerName;
        }
        if (null === $name) {
            return null;
        }

        $today = self::keyed($this->calls->totals(self::startOfDay($now), $now + 60, 'consumer', new CallQuery(consumerId: $id)));

        return $this->row($id, $name, $key, $traffic[$id] ?? null, $today);
    }

    /**
     * @return list<LimitArray>
     */
    public function limitsOf(?string $plan): array
    {
        $all = $this->plans?->all() ?? [];

        return $all[$plan ?? ''] ?? $all[$this->defaultPlan() ?? ''] ?? [];
    }

    private function defaultPlan(): ?string
    {
        return $this->plans?->defaultPlan();
    }

    private function anonymousPlan(): ?string
    {
        return $this->plans?->anonymousPlan();
    }

    public static function startOfDay(int $now): int
    {
        return intdiv($now, 86400) * 86400;
    }

    /**
     * @param list<LimitArray> $limits
     */
    public static function limit(array $limits, int $window): ?int
    {
        foreach ($limits as $limit) {
            if ($window === $limit['window']) {
                return $limit['limit'];
            }
        }

        return null;
    }

    /**
     * @param array<string, Stats>                                      $today
     * @param array{array<string, CallRecord>, array<string, int>}|null $activity
     */
    private function row(string $id, string $name, ?ApiKey $key, ?Stats $stats, array $today, ?array $activity = null): ConsumerRow
    {
        $now = $this->now();
        $plan = null !== $key ? ($key->plan ?? $this->defaultPlan()) : null;
        $limits = null !== $key ? $this->limitsOf($plan) : [];
        $last = null === $activity ? ($this->calls->recent(new CallQuery(consumerId: $id, limit: 1))[0] ?? null) : ($activity[0][$id] ?? null);
        $peak = null;
        if (null !== $activity && null !== $last && $last->occurredAt >= ($now - 86400) * 1000) {
            $peak = $activity[1][$id] ?? 0;
        } elseif (null !== $last && $last->occurredAt >= ($now - 86400) * 1000) {
            $peak = 0;
            foreach ($this->calls->series($now - 86400, $now + 60, new CallQuery(consumerId: $id)) as $minute) {
                $peak = max($peak, $minute->calls);
            }
        }

        return new ConsumerRow(
            $id,
            $name,
            $key,
            $plan,
            $stats,
            ($today[$id] ?? null)->calls ?? 0,
            self::limit($limits, 86400),
            self::limit($limits, 60),
            $peak,
            $last,
        );
    }

    /**
     * @return array<string, ApiKey>
     */
    private function keys(): array
    {
        if (null === $this->keys) {
            $this->keys = [];
            if ($this->provider instanceof ListableApiKeyProviderInterface) {
                foreach ($this->provider->all() as $key) {
                    $this->keys[$key->id] = $key;
                }
            }
        }

        return $this->keys;
    }

    /**
     * @param list<Stats> $stats
     *
     * @return array<string, Stats>
     */
    private static function keyed(array $stats): array
    {
        $keyed = [];
        foreach ($stats as $item) {
            $keyed[$item->key] = $item;
        }

        return $keyed;
    }

    private function now(): int
    {
        return ($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp();
    }
}
