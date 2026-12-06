<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Symfony\Contracts\Service\ResetInterface;
use Tollbooth\Monitoring\ActiveConsumersInterface;
use Tollbooth\Monitoring\CallBatchInterface;
use Tollbooth\Monitoring\CallBreakdownInterface;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\CallRecorderInterface;
use Tollbooth\Monitoring\ConsumerActivityInterface;
use Tollbooth\Monitoring\ErrorGroup;
use Tollbooth\Monitoring\LatencyHistogram;
use Tollbooth\Monitoring\RollupInterface;
use Tollbooth\Monitoring\Stats;

final readonly class DoctrineCallStorage implements CallRecorderInterface, CallReaderInterface, CallBatchInterface, CallBreakdownInterface, RollupInterface, ActiveConsumersInterface, ConsumerActivityInterface, ResetInterface
{
    private const string ROLLED_UNTIL = 'rolled_until';
    private const string PURGED_AT = 'purged_before';
    private const int GRACE = 60;

    private string $calls;
    private string $minutes;
    private string $state;
    private MonitoringSchema $schema;

    /**
     * @var \ArrayObject<string, ?int>
     */
    private \ArrayObject $memo;

    /**
     * The aggregates read in this request, by query: a page that reads one group over several windows reads the same
     * last seconds for each, and two of its parts may ask for the same window.
     *
     * @var \ArrayObject<string, list<array<string, mixed>>>
     */
    private \ArrayObject $read;

    public function __construct(
        private Connection $connection,
        string $tablePrefix = 'tollbooth_',
    ) {
        $this->schema = new MonitoringSchema($connection, $tablePrefix);
        $this->calls = $this->schema->calls();
        $this->minutes = $this->schema->minutes();
        $this->state = $this->schema->state();
        /** @var \ArrayObject<string, ?int> $memo */
        $memo = new \ArrayObject();
        $this->memo = $memo;
        /** @var \ArrayObject<string, list<array<string, mixed>>> $read */
        $read = new \ArrayObject();
        $this->read = $read;
    }

    public function reset(): void
    {
        $this->memo->exchangeArray([]);
        $this->read->exchangeArray([]);
    }

    public function record(CallRecord $call): void
    {
        $this->read->exchangeArray([]);
        $this->connection->insert($this->calls, [
            'id' => $call->id,
            'occurred_at' => $call->occurredAt,
            'minute' => $call->minute(),
            'group_name' => $call->group,
            'endpoint' => $call->endpoint,
            'method' => $call->method,
            'path' => mb_substr($call->path, 0, 1024),
            'status' => $call->status,
            'duration' => $call->duration,
            'latency_bucket' => LatencyHistogram::bucket($call->duration),
            'consumer_id' => mb_substr($call->consumerId, 0, 190),
            'consumer_name' => mb_substr($call->consumerName, 0, 190),
            'auth_method' => $call->authMethod,
            'ip' => $call->ip,
            'response_size' => $call->responseSize,
            'error' => $call->error,
            'steps' => json_encode($call->steps, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
            'limiters' => null === $call->limiters ? null : json_encode($call->limiters, \JSON_THROW_ON_ERROR),
        ]);
    }

    public function rollup(int $now): int
    {
        $this->read->exchangeArray([]);
        $until = intdiv($now - self::GRACE, 60) * 60;
        $from = $this->rolledUntil() ?? $this->oldestMinute();
        if (null === $from || $from >= $until) {
            return 0;
        }

        try {
            return $this->aggregate($from, $until);
        } catch (UniqueConstraintViolationException) {
            return 0;
        }
    }

    private function aggregate(int $from, int $until): int
    {
        return (int) $this->connection->transactional(function (Connection $connection) use ($from, $until): int {
            $columns = ['minute', 'group_name', 'endpoint', 'consumer_id', 'consumer_name', 'calls', 'client_errors', 'server_errors', 'throttled', 'duration_sum', 'duration_max', ...$this->latencyColumns()];
            $select = $this->rawAggregate(['minute', 'group_name', 'endpoint', 'consumer_id'])
                ->addSelect('MAX(consumer_name) AS consumer_name')
                ->andWhere('minute >= :from AND minute < :until')
                ->setParameter('from', $from, ParameterType::INTEGER)
                ->setParameter('until', $until, ParameterType::INTEGER);

            $rows = $connection->executeStatement(
                \sprintf('INSERT INTO %s (%s) SELECT %s FROM (%s) aggregated', $this->minutes, implode(', ', $columns), implode(', ', $columns), $select->getSQL()),
                $select->getParameters(),
                $select->getParameterTypes(),
            );

            $this->saveRolledUntil($until);

            return (int) $rows;
        });
    }

    /**
     * @return array{calls: int, minutes: int}
     */
    public function purge(int $callsBefore, int $minutesBefore): array
    {
        $this->read->exchangeArray([]);
        $purged = [
            'calls' => (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE occurred_at < ?', $this->calls), [$callsBefore * 1000]),
            'minutes' => (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE minute < ?', $this->minutes), [$minutesBefore]),
        ];
        $this->saveState(self::PURGED_AT, $callsBefore);

        return $purged;
    }

    /**
     * @return array{rolled_until: ?int, purged_before: ?int, oldest_call: ?int}
     */
    public function maintenanceState(): array
    {
        $oldest = $this->connection->fetchOne(\sprintf('SELECT MIN(occurred_at) FROM %s', $this->calls));

        return [
            'rolled_until' => $this->rolledUntil(),
            'purged_before' => $this->stateValue(self::PURGED_AT),
            'oldest_call' => false === $oldest || null === $oldest ? null : intdiv((int) self::scalar($oldest), 1000),
        ];
    }

    public function consumerCount(int $from, int $to, ?CallQuery $filter = null): int
    {
        // Same period as totals(): from the start of its minute, rolled minutes then raw calls.
        $from = intdiv($from, 60) * 60;
        $rolledUntil = max($from, min($to, $this->rolledUntil() ?? $from));
        $parts = [];
        $parameters = [];
        $types = [];
        foreach ([[$this->minutes, $from, $rolledUntil], [$this->calls, $rolledUntil, $to]] as $i => [$table, $start, $end]) {
            if ($end <= $start) {
                continue;
            }
            $builder = $this->connection->createQueryBuilder()
                ->select('DISTINCT consumer_id')
                ->from($table)
                ->where(\sprintf('minute >= :from%1$d AND minute < :until%1$d', $i))
                ->setParameter('from'.$i, $start, ParameterType::INTEGER)
                ->setParameter('until'.$i, $end, ParameterType::INTEGER);
            $this->filter($builder, $filter);
            $parts[] = $builder->getSQL();
            $parameters += $builder->getParameters();
            $types += $builder->getParameterTypes();
        }
        if ([] === $parts) {
            return 0;
        }

        return (int) self::scalar($this->connection->fetchOne('SELECT COUNT(*) FROM ('.implode(' UNION ', $parts).') seen', $parameters, $types));
    }

    public function activeConsumers(int $from, int $to, int $buckets, ?CallQuery $filter = null): array
    {
        $buckets = max(1, $buckets);
        $size = max(1, intdiv($to - $from, $buckets));
        $rolledUntil = max($from, min($to, $this->rolledUntil() ?? $from));
        // The database counts the consumers of each bucket: a day of a busy API is thousands of (bucket, consumer)
        // pairs. The bucket is computed without FLOOR, which SQLite lacks, and without "/" rounding on MySQL.
        // The remainder of the period joins the last bucket.
        $bucket = 'CASE WHEN minute - :origin >= :lastStart THEN :last ELSE (minute - :origin - (minute - :origin) % :size) / :size END';
        $parts = [];
        $parameters = ['origin' => $from, 'size' => $size, 'lastStart' => ($buckets - 1) * $size, 'last' => $buckets - 1];
        $types = ['origin' => ParameterType::INTEGER, 'size' => ParameterType::INTEGER, 'lastStart' => ParameterType::INTEGER, 'last' => ParameterType::INTEGER];
        foreach ([[$this->minutes, $from, $rolledUntil], [$this->calls, $rolledUntil, $to]] as $i => [$table, $start, $end]) {
            if ($end <= $start) {
                continue;
            }
            $builder = $this->connection->createQueryBuilder()
                ->select('DISTINCT '.$bucket.' AS bucket', 'consumer_id')
                ->from($table)
                ->where(\sprintf('minute >= :from%1$d AND minute < :until%1$d', $i))
                ->setParameter('from'.$i, $start, ParameterType::INTEGER)
                ->setParameter('until'.$i, $end, ParameterType::INTEGER);
            $this->filter($builder, $filter);
            $parts[] = $builder->getSQL();
            $parameters += $builder->getParameters();
            $types += $builder->getParameterTypes();
        }

        $counts = array_fill(0, $buckets, 0);
        if ([] === $parts) {
            return $counts;
        }
        // UNION, not UNION ALL: a consumer seen in both tables within one bucket counts once.
        foreach ($this->connection->fetchAllAssociative('SELECT bucket, COUNT(*) AS consumers FROM ('.implode(' UNION ', $parts).') seen GROUP BY bucket', $parameters, $types) as $row) {
            $index = min($buckets - 1, max(0, (int) self::scalar($row['bucket'] ?? 0)));
            $counts[$index] += (int) self::scalar($row['consumers'] ?? 0);
        }

        return array_values($counts);
    }

    public function lastCalls(array $consumers): array
    {
        if ([] === $consumers) {
            return [];
        }

        $latest = $this->connection->createQueryBuilder()
            ->select('MAX(id)')
            ->from($this->calls)
            ->where('consumer_id IN (:consumers)')
            ->groupBy('consumer_id');
        $rows = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->calls)
            ->where(\sprintf('id IN (%s)', $latest->getSQL()))
            ->setParameter('consumers', $consumers, ArrayParameterType::STRING)
            ->executeQuery()
            ->fetchAllAssociative();

        $calls = [];
        foreach (array_map($this->hydrate(...), $rows) as $call) {
            $calls[$call->consumerId] = $call;
        }

        return $calls;
    }

    public function lastCallTimes(string $group, int $since, bool $failed = false, ?array $consumers = null): array
    {
        if ([] === $consumers) {
            return [];
        }
        $builder = $this->connection->createQueryBuilder()
            ->select('consumer_id', 'MAX(occurred_at) AS last_at')
            ->from($this->calls)
            ->where('occurred_at >= :since AND group_name = :group AND consumer_id IS NOT NULL')
            ->groupBy('consumer_id')
            ->setParameter('since', $since, ParameterType::INTEGER)
            ->setParameter('group', $group);
        if ($failed) {
            $builder->andWhere('status >= 500 AND status < 600');
        }
        if (null !== $consumers) {
            $builder->andWhere('consumer_id IN (:consumers)')->setParameter('consumers', $consumers, ArrayParameterType::STRING);
        }

        $times = [];
        foreach ($builder->executeQuery()->fetchAllAssociative() as $row) {
            $times[(string) self::scalar($row['consumer_id'])] = (int) self::scalar($row['last_at']);
        }

        return $times;
    }

    public function topConsumers(int $from, int $to, CallQuery $filter, bool $throttledOnly, int $limit): array
    {
        $from = intdiv($from, 60) * 60;
        $rolledUntil = max($from, min($to, $this->rolledUntil() ?? $from));
        $parts = [];
        $parameters = [];
        $types = [];
        foreach ([
            [$this->minutes, $from, $rolledUntil, 'SUM(calls)', 'SUM(throttled)'],
            [$this->calls, $rolledUntil, $to, 'COUNT(*)', 'SUM(CASE WHEN status = 429 THEN 1 ELSE 0 END)'],
        ] as $i => [$table, $start, $end, $calls, $throttled]) {
            if ($end <= $start) {
                continue;
            }
            $builder = $this->connection->createQueryBuilder()
                ->select('consumer_id', 'MAX(consumer_name) AS label', $calls.' AS calls', $throttled.' AS throttled')
                ->from($table)
                ->where(\sprintf('minute >= :from%1$d AND minute < :until%1$d', $i))
                ->groupBy('consumer_id')
                ->setParameter('from'.$i, $start, ParameterType::INTEGER)
                ->setParameter('until'.$i, $end, ParameterType::INTEGER);
            $this->filter($builder, $filter);
            $parts[] = $builder->getSQL();
            $parameters += $builder->getParameters();
            $types += $builder->getParameterTypes();
        }
        if ([] === $parts) {
            return ['consumers' => [], 'count' => 0];
        }

        // The database adds the rolled and raw parts up, counts the consumers and keeps the first few: the page names two.
        $sql = \sprintf(
            'SELECT consumer_id, label, COUNT(*) OVER () AS total FROM (SELECT consumer_id, MAX(label) AS label, SUM(calls) AS calls FROM (%s) parts GROUP BY consumer_id%s) consumers ORDER BY calls DESC, consumer_id',
            implode(' UNION ALL ', $parts),
            $throttledOnly ? ' HAVING SUM(throttled) > 0' : '',
        );
        $rows = $this->connection->fetchAllAssociative($this->connection->getDatabasePlatform()->modifyLimitQuery($sql, max(1, $limit)), $parameters, $types);
        $consumers = [];
        foreach ($rows as $row) {
            $id = (string) self::scalar($row['consumer_id'] ?? '');
            $consumers[] = ['id' => $id, 'label' => (string) (self::scalar($row['label'] ?? null) ?? $id)];
        }

        return ['consumers' => $consumers, 'count' => [] === $rows ? 0 : (int) self::scalar($rows[0]['total'] ?? 0)];
    }

    public function consumerTotals(array $consumers, int $from, int $to, string $group): array
    {
        $totals = [];
        foreach (array_chunk($consumers, 500) as $chunk) {
            foreach ($this->stats(['consumer_id'], $from, $to, new CallQuery(group: $group), 'MAX(consumer_name)', $chunk) as $row) {
                $id = (string) self::scalar($row['consumer_id']);
                $stats = $this->toStats($id, (string) (self::scalar($row['label'] ?? null) ?? $id), $row);
                $totals[$id] = isset($totals[$id]) ? $totals[$id]->merge($stats) : $stats;
            }
        }

        return array_values($totals);
    }

    public function callsByEndpoint(array $consumers, int $from, int $to, ?string $group = null): array
    {
        $calls = [];
        foreach (array_chunk($consumers, 500) as $chunk) {
            $filter = new CallQuery(group: $group);
            foreach ($this->stats(['consumer_id', 'endpoint'], $from, $to, $filter, null, $chunk) as $row) {
                $consumer = (string) self::scalar($row['consumer_id']);
                $endpoint = (string) self::scalar($row['endpoint']);
                $calls[$consumer][$endpoint] = ($calls[$consumer][$endpoint] ?? 0) + (int) self::scalar($row['calls']);
            }
        }

        return $calls;
    }

    public function minutePeaks(int $from, int $to): array
    {
        $from = intdiv($from, 60) * 60;
        $rolledUntil = max($from, min($to, $this->rolledUntil() ?? $from));
        $peaks = [];
        foreach ([[$this->minutes, 'SUM(calls)', $from, $rolledUntil], [$this->calls, 'COUNT(*)', $rolledUntil, $to]] as [$table, $count, $start, $end]) {
            if ($end <= $start) {
                continue;
            }
            $sql = \sprintf('SELECT consumer_id, MAX(per_minute) AS peak FROM (SELECT consumer_id, minute, %s AS per_minute FROM %s WHERE minute >= ? AND minute < ? GROUP BY consumer_id, minute) by_minute GROUP BY consumer_id', $count, $table);
            foreach ($this->connection->fetchAllAssociative($sql, [$start, $end], [ParameterType::INTEGER, ParameterType::INTEGER]) as $row) {
                $consumer = (string) self::scalar($row['consumer_id'] ?? '');
                $peaks[$consumer] = max($peaks[$consumer] ?? 0, (int) self::scalar($row['peak'] ?? 0));
            }
        }

        return $peaks;
    }

    public function recent(CallQuery $query): array
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->calls)
            ->orderBy('id', 'DESC')
            ->setMaxResults(max(1, min($query->limit, 500)));
        $this->filter($builder, $query, true);

        if (null !== $query->since) {
            $builder->andWhere('occurred_at >= :since')->setParameter('since', $query->since, ParameterType::INTEGER);
        }

        if (null !== $query->before) {
            $builder->andWhere('id < :before')->setParameter('before', $query->before);
        }

        if (null !== $query->after) {
            $builder->andWhere('(occurred_at > :after_at OR (occurred_at = :after_at AND id > :after))')
                ->setParameter('after', $query->after)
                ->setParameter('after_at', $this->recordedAt($query->after), ParameterType::INTEGER);
        }

        return array_map($this->hydrate(...), $builder->executeQuery()->fetchAllAssociative());
    }

    public function find(string $id): ?CallRecord
    {
        $row = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->calls)
            ->where('id = :id')
            ->setParameter('id', $id)
            ->executeQuery()
            ->fetchAssociative();

        return false === $row ? null : $this->hydrate($row);
    }

    public function findEach(array $ids): array
    {
        $calls = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->connection->createQueryBuilder()
                ->select('*')->from($this->calls)->where('id IN (:ids)')->setParameter('ids', $chunk, ArrayParameterType::STRING)
                ->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $call = $this->hydrate($row);
                $calls[$call->id] = $call;
            }
        }

        return $calls;
    }

    private function recordedAt(string $id): int
    {
        $at = $this->connection->fetchOne(\sprintf('SELECT occurred_at FROM %s WHERE id = ?', $this->calls), [$id]);
        if (false !== $at && null !== $at) {
            return (int) self::scalar($at);
        }

        return 1 === preg_match('/^[0-9a-f]{12}/', $id) ? (int) hexdec(substr($id, 0, 12)) : 0;
    }

    public function series(int $from, int $to, ?CallQuery $filter = null): array
    {
        $series = [];
        foreach ($this->stats(['minute'], $from, $to, $filter) as $row) {
            $minute = (int) self::scalar($row['minute']);
            $stats = $this->toStats((string) $minute, (string) $minute, $row);
            $series[$minute] = isset($series[$minute]) ? $series[$minute]->merge($stats) : $stats;
        }
        ksort($series);

        return $series;
    }

    public function totals(int $from, int $to, string $by, ?CallQuery $filter = null): array
    {
        $key = 'endpoint' === $by ? 'endpoint' : 'consumer_id';
        $totals = [];
        foreach ($this->stats('endpoint' === $by ? ['endpoint'] : ['consumer_id'], $from, $to, $filter, 'endpoint' === $by ? 'MAX(group_name)' : 'MAX(consumer_name)') as $row) {
            $id = (string) self::scalar($row[$key]);
            $stats = $this->toStats($id, (string) (self::scalar($row['label'] ?? null) ?? $id), $row);
            $totals[$id] = isset($totals[$id]) ? $totals[$id]->merge($stats) : $stats;
        }

        $totals = array_values($totals);
        usort($totals, static fn (Stats $a, Stats $b): int => [$b->calls, $a->key] <=> [$a->calls, $b->key]);

        return $totals;
    }

    public function statuses(int $from, int $to, ?CallQuery $filter = null): array
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('status', 'COUNT(*) AS calls')
            ->from($this->calls)
            ->where('occurred_at >= :from AND occurred_at < :to')
            ->groupBy('status')
            ->orderBy('calls', 'DESC')
            ->addOrderBy('status')
            ->setParameter('from', $from * 1000, ParameterType::INTEGER)
            ->setParameter('to', $to * 1000, ParameterType::INTEGER);
        $this->filter($builder, $filter, true);

        $statuses = [];
        foreach ($builder->executeQuery()->fetchAllAssociative() as $row) {
            $statuses[(int) self::scalar($row['status'])] = (int) self::scalar($row['calls']);
        }

        return $statuses;
    }

    public function errors(int $from, int $to, ?CallQuery $filter = null, int $limit = 10): array
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('status', 'error', 'COUNT(*) AS calls', 'COUNT(DISTINCT consumer_id) AS consumers', 'MAX(occurred_at) AS last_seen')
            ->from($this->calls)
            ->where('occurred_at >= :from AND occurred_at < :to AND status >= 400')
            ->groupBy('status', 'error')
            ->orderBy('calls', 'DESC')
            ->addOrderBy('last_seen', 'DESC')
            ->setMaxResults(max(1, $limit))
            ->setParameter('from', $from * 1000, ParameterType::INTEGER)
            ->setParameter('to', $to * 1000, ParameterType::INTEGER);
        $this->filter($builder, $filter, true);

        return array_map(static fn (array $row): ErrorGroup => new ErrorGroup(
            (int) self::scalar($row['status']),
            null === $row['error'] ? null : (string) self::scalar($row['error']),
            (int) self::scalar($row['calls']),
            (int) self::scalar($row['consumers']),
            (int) self::scalar($row['last_seen']),
        ), $builder->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return list<string>
     */
    public function setupSql(): array
    {
        return $this->schema->pendingSql();
    }

    /**
     * @return list<string>
     */
    public function setup(): array
    {
        return $this->schema->apply();
    }

    /**
     * @param list<string>      $groupBy
     * @param list<string>|null $consumers only the calls of these consumers
     *
     * @return list<array<string, mixed>>
     */
    private function stats(array $groupBy, int $from, int $to, ?CallQuery $filter, ?string $label = null, ?array $consumers = null): array
    {
        $from = intdiv($from, 60) * 60;
        $rolledUntil = max($from, min($to, $this->rolledUntil() ?? $from));
        $rows = [];

        if ($rolledUntil > $from) {
            $sums = implode(', ', array_map(static fn (string $column): string => \sprintf('SUM(%1$s) AS %1$s', $column), ['calls', 'client_errors', 'server_errors', 'throttled', 'duration_sum', ...$this->latencyColumns()]));
            $builder = $this->connection->createQueryBuilder()
                ->select(...$groupBy)
                ->addSelect($sums, 'MAX(duration_max) AS duration_max')
                ->from($this->minutes)
                ->where('minute >= :from AND minute < :until')
                ->groupBy(...$groupBy)
                ->setParameter('from', $from, ParameterType::INTEGER)
                ->setParameter('until', $rolledUntil, ParameterType::INTEGER);
            if (null !== $label) {
                $builder->addSelect($label.' AS label');
            }
            $this->filter($builder, $filter);
            if (null !== $consumers) {
                $builder->andWhere('consumer_id IN (:consumers)')->setParameter('consumers', $consumers, ArrayParameterType::STRING);
            }
            $rows = $this->readOnce($builder);
        }

        $raw = $this->rawAggregate($groupBy)
            ->andWhere('minute >= :from AND minute < :until')
            ->setParameter('from', $rolledUntil, ParameterType::INTEGER)
            ->setParameter('until', $to, ParameterType::INTEGER);
        if (null !== $label) {
            $raw->addSelect($label.' AS label');
        }
        $this->filter($raw, $filter);
        if (null !== $consumers) {
            $raw->andWhere('consumer_id IN (:consumers)')->setParameter('consumers', $consumers, ArrayParameterType::STRING);
        }

        return [...$rows, ...$this->readOnce($raw)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readOnce(QueryBuilder $query): array
    {
        $key = hash('xxh128', serialize([$query->getSQL(), $query->getParameters()]));
        $rows = $this->read[$key] ?? null;
        if (null === $rows) {
            $rows = $query->executeQuery()->fetchAllAssociative();
            $this->read[$key] = $rows;
        }

        return $rows;
    }

    /**
     * @param list<string> $groupBy
     */
    private function rawAggregate(array $groupBy): QueryBuilder
    {
        $latency = [];
        foreach ($this->latencyColumns() as $index => $column) {
            $latency[] = \sprintf('SUM(CASE WHEN latency_bucket = %d THEN 1 ELSE 0 END) AS %s', $index, $column);
        }

        return $this->connection->createQueryBuilder()
            ->select(...$groupBy)
            ->addSelect(
                'COUNT(*) AS calls',
                'SUM(CASE WHEN status >= 400 AND status < 500 AND status <> 429 THEN 1 ELSE 0 END) AS client_errors',
                'SUM(CASE WHEN status >= 500 THEN 1 ELSE 0 END) AS server_errors',
                'SUM(CASE WHEN status = 429 THEN 1 ELSE 0 END) AS throttled',
                'SUM(duration) AS duration_sum',
                'MAX(duration) AS duration_max',
                ...$latency,
            )
            ->from($this->calls)
            ->where('1 = 1')
            ->groupBy(...$groupBy);
    }

    private function filter(QueryBuilder $builder, ?CallQuery $query, bool $byStatus = false): void
    {
        // The calls of webhooks are counted apart: a query that names no group reads the API calls only.
        if (null === $query?->group) {
            $builder->andWhere('group_name <> :webhooks')->setParameter('webhooks', CallRecord::WEBHOOKS);
        }
        if (null === $query) {
            return;
        }

        foreach (['endpoint' => $query->endpoint, 'group_name' => $query->group, 'consumer_id' => $query->consumerId] as $column => $value) {
            if (null !== $value) {
                $builder->andWhere(\sprintf('%1$s = :%1$s', $column))->setParameter($column, $value);
            }
        }

        if (!$byStatus) {
            return;
        }
        if (null !== $query->statusClass) {
            $builder->andWhere('status >= :status_from AND status < :status_to')
                ->setParameter('status_from', $query->statusClass * 100, ParameterType::INTEGER)
                ->setParameter('status_to', $query->statusClass * 100 + 100, ParameterType::INTEGER);
        }
        if (null !== $query->status) {
            $builder->andWhere('status = :status')->setParameter('status', $query->status, ParameterType::INTEGER);
        }
        if (null !== $query->minDuration) {
            $builder->andWhere('duration >= :min_duration')->setParameter('min_duration', $query->minDuration);
        }
        if (null !== $query->id) {
            $builder->andWhere('id = :id')->setParameter('id', $query->id);
        }
    }

    /**
     * @return list<array{name: string, limit: int, window: int, remaining: int, reset: int}>|null
     */
    private static function limiters(mixed $value): ?array
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }
        $decoded = json_decode($value, true);
        if (!\is_array($decoded)) {
            return null;
        }

        $limiters = [];
        foreach ($decoded as $limiter) {
            if (\is_array($limiter) && \is_string($limiter['name'] ?? null)) {
                $limiters[] = [
                    'name' => $limiter['name'],
                    'limit' => (int) self::scalar($limiter['limit'] ?? 0),
                    'window' => (int) self::scalar($limiter['window'] ?? 0),
                    'remaining' => (int) self::scalar($limiter['remaining'] ?? 0),
                    'reset' => (int) self::scalar($limiter['reset'] ?? 0),
                ];
            }
        }

        return $limiters;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): CallRecord
    {
        $steps = json_decode((string) self::scalar($row['steps'] ?? '{}'), true);

        return new CallRecord(
            id: (string) self::scalar($row['id']),
            occurredAt: (int) self::scalar($row['occurred_at']),
            endpoint: (string) self::scalar($row['endpoint']),
            group: (string) self::scalar($row['group_name']),
            method: (string) self::scalar($row['method']),
            path: (string) self::scalar($row['path']),
            status: (int) self::scalar($row['status']),
            duration: (float) self::scalar($row['duration']),
            consumerId: (string) self::scalar($row['consumer_id']),
            consumerName: (string) self::scalar($row['consumer_name']),
            authMethod: (string) self::scalar($row['auth_method']),
            ip: null === $row['ip'] ? null : (string) self::scalar($row['ip']),
            responseSize: null === $row['response_size'] ? null : (int) self::scalar($row['response_size']),
            error: null === $row['error'] ? null : (string) self::scalar($row['error']),
            steps: self::steps($steps),
            limiters: self::limiters($row['limiters'] ?? null),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toStats(string $key, string $label, array $row): Stats
    {
        return new Stats(
            key: $key,
            label: $label,
            calls: (int) self::scalar($row['calls']),
            clientErrors: (int) self::scalar($row['client_errors']),
            serverErrors: (int) self::scalar($row['server_errors']),
            throttled: (int) self::scalar($row['throttled']),
            durationSum: (float) self::scalar($row['duration_sum']),
            durationMax: (float) self::scalar($row['duration_max']),
            latency: array_map(static fn (string $column): int => (int) self::scalar($row[$column] ?? 0), $this->latencyColumns()),
        );
    }

    /**
     * @return list<string>
     */
    private function latencyColumns(): array
    {
        return MonitoringSchema::latencyColumns();
    }

    private function rolledUntil(): ?int
    {
        if (!$this->memo->offsetExists(self::ROLLED_UNTIL)) {
            $this->memo[self::ROLLED_UNTIL] = $this->stateValue(self::ROLLED_UNTIL);
        }
        $value = $this->memo[self::ROLLED_UNTIL];

        return \is_int($value) ? $value : null;
    }

    private function stateValue(string $name): ?int
    {
        $value = $this->connection->fetchOne(\sprintf('SELECT value FROM %s WHERE name = ?', $this->state), [$name]);

        return false === $value || null === $value ? null : (int) self::scalar($value);
    }

    private function oldestMinute(): ?int
    {
        $value = $this->connection->fetchOne(\sprintf('SELECT MIN(minute) FROM %s', $this->calls));

        return false === $value || null === $value ? null : (int) self::scalar($value);
    }

    private function saveRolledUntil(int $until): void
    {
        $this->saveState(self::ROLLED_UNTIL, $until);
        $this->memo[self::ROLLED_UNTIL] = $until;
    }

    private function saveState(string $name, int $value): void
    {
        $updated = $this->connection->update($this->state, ['value' => $value], ['name' => $name]);
        if (0 === $updated) {
            $this->connection->insert($this->state, ['name' => $name, 'value' => $value]);
        }
    }

    /**
     * @return array<string, float>
     */
    private static function steps(mixed $decoded): array
    {
        $steps = [];
        foreach (\is_array($decoded) ? $decoded : [] as $name => $value) {
            if (\is_string($name) && is_numeric($value)) {
                $steps[$name] = (float) $value;
            }
        }

        return $steps;
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        return \is_scalar($value) || null === $value ? $value : null;
    }
}
