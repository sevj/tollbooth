<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Contracts\Service\ResetInterface;
use Tollbooth\Core\Doctrine\StoredValue;
use Tollbooth\Inbound\Attempt;
use Tollbooth\Inbound\Channel;
use Tollbooth\Inbound\PollState;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;

/**
 * @internal
 */
final readonly class DoctrineReceptionStore implements ReceptionStoreInterface, ResetInterface
{
    private SourceReadings $readings;
    private string $receptions;
    private string $attempts;
    private string $states;
    private InboundSchema $schema;

    /**
     * @param list<string> $sources the configured sources, so that reading all of them at once stays on the index by source
     */
    public function __construct(
        private Connection $connection,
        string $tablePrefix = 'tollbooth_',
        private array $sources = [],
    ) {
        $this->schema = new InboundSchema($connection, $tablePrefix);
        $this->receptions = $this->schema->receptions();
        $this->attempts = $this->schema->attempts();
        $this->states = $this->schema->states();
        $this->readings = new SourceReadings();
    }

    public function reset(): void
    {
        $this->readings->forget();
    }

    public function add(Reception $reception): void
    {
        $this->readings->forget();
        $this->connection->insert($this->receptions, [
            'id' => $reception->id,
            'source' => $reception->source,
            'channel' => $reception->channel->value,
            'state' => $reception->state->value,
            'received_at' => StoredValue::at($reception->receivedAt),
            'external_id' => $reception->externalId,
            'fingerprint' => $reception->fingerprint,
            'size' => $reception->size,
            'content_type' => $reception->contentType,
            'content_path' => $reception->contentPath,
            'metadata' => json_encode($reception->metadata, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'verification' => $reception->verification,
            'error' => null === $reception->error ? null : mb_substr($reception->error, 0, 1000),
            'attempts' => $reception->attempts,
            'handled_at' => StoredValue::at($reception->handledAt),
            'duplicate_of' => $reception->duplicateOf,
            'started' => $reception->started,
            'claimed_by' => $reception->claimedBy,
            'lease_until' => StoredValue::at($reception->leaseUntil),
            'held_until' => StoredValue::at($reception->heldUntil),
            'held_since' => StoredValue::at($reception->heldSince),
            'held_reason' => null === $reception->heldReason ? null : mb_substr($reception->heldReason, 0, 1000),
        ]);
    }

    public function save(Reception $reception): void
    {
        $this->readings->forget();
        $this->connection->update($this->receptions, [
            'state' => $reception->state->value,
            'error' => null === $reception->error ? null : mb_substr($reception->error, 0, 1000),
            'attempts' => $reception->attempts,
            'handled_at' => StoredValue::at($reception->handledAt),
            'content_path' => $reception->contentPath,
            'started' => $reception->started,
            'metadata' => json_encode($reception->metadata, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'claimed_by' => $reception->claimedBy,
            'lease_until' => StoredValue::at($reception->leaseUntil),
            'held_until' => StoredValue::at($reception->heldUntil),
            'held_since' => StoredValue::at($reception->heldSince),
            'held_reason' => null === $reception->heldReason ? null : mb_substr($reception->heldReason, 0, 1000),
        ], ['id' => $reception->id]);
    }

    public function claim(string $source, string $consumer, int $limit, \DateTimeImmutable $leaseUntil, \DateTimeImmutable $now): array
    {
        $this->readings->forget();
        $this->releaseExpired($now);
        $ids = $this->connection->createQueryBuilder()
            ->select('id')->from($this->receptions)
            ->where('source = :source AND state = :received')
            ->orderBy('received_at')->addOrderBy('id')
            ->setMaxResults($limit)
            ->setParameter('source', $source)
            ->setParameter('received', ReceptionState::Received->value)
            ->executeQuery()->fetchFirstColumn();
        if ([] === $ids) {
            return [];
        }

        // Two consumers may read the same ids: the state in the WHERE lets only one of them take each.
        $this->connection->createQueryBuilder()
            ->update($this->receptions)
            ->set('state', ':claimed')->set('claimed_by', ':consumer')->set('lease_until', ':until')
            ->where('id IN (:ids) AND state = :received')
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->setParameter('consumer', $consumer)
            ->setParameter('until', StoredValue::at($leaseUntil))
            ->setParameter('ids', array_map(self::str(...), $ids), ArrayParameterType::STRING)
            ->setParameter('received', ReceptionState::Received->value)
            ->executeStatement();

        return array_values(array_filter($this->held($consumer), static fn (Reception $reception): bool => \in_array($reception->id, $ids, true)));
    }

    public function held(string $consumer): array
    {
        return array_map(self::reception(...), $this->connection->createQueryBuilder()
            ->select('*')->from($this->receptions)
            ->where('claimed_by = :consumer AND state = :claimed')
            ->orderBy('received_at')->addOrderBy('id')
            ->setParameter('consumer', $consumer)
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->executeQuery()->fetchAllAssociative());
    }

    public function renew(string $consumer, \DateTimeImmutable $leaseUntil): int
    {
        return (int) $this->connection->createQueryBuilder()
            ->update($this->receptions)
            ->set('lease_until', ':until')
            ->where('claimed_by = :consumer AND state = :claimed')
            ->setParameter('until', StoredValue::at($leaseUntil))
            ->setParameter('consumer', $consumer)
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->executeStatement();
    }

    public function release(string $consumer): int
    {
        $this->readings->forget();

        return (int) $this->connection->createQueryBuilder()
            ->update($this->receptions)
            ->set('state', ':received')->set('claimed_by', 'NULL')->set('lease_until', 'NULL')
            ->where('claimed_by = :consumer AND state = :claimed')
            ->setParameter('received', ReceptionState::Received->value)
            ->setParameter('consumer', $consumer)
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->executeStatement();
    }

    public function releaseExpired(\DateTimeImmutable $now): int
    {
        $this->readings->forget();

        return (int) $this->connection->createQueryBuilder()
            ->update($this->receptions)
            ->set('state', ':received')->set('claimed_by', 'NULL')->set('lease_until', 'NULL')
            ->where('state = :claimed AND lease_until < :now')
            ->setParameter('received', ReceptionState::Received->value)
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->setParameter('now', StoredValue::at($now))
            ->executeStatement();
    }

    public function heldDue(\DateTimeImmutable $now, int $limit = 100): array
    {
        $this->readings->forget();
        $ids = $this->connection->createQueryBuilder()
            ->select('id')->from($this->receptions)
            ->where('state = :held AND held_until <= :now')
            ->orderBy('held_until')
            ->setMaxResults($limit)
            ->setParameter('held', ReceptionState::Held->value)
            ->setParameter('now', StoredValue::at($now))
            ->executeQuery()->fetchFirstColumn();

        // Taken back to "received", one row at a time and only if still held: of two resumes, only one gets each.
        $taken = [];
        foreach (array_map(self::str(...), $ids) as $id) {
            $updated = $this->connection->createQueryBuilder()
                ->update($this->receptions)
                ->set('state', ':received')
                ->where('id = :id AND state = :held')
                ->setParameter('received', ReceptionState::Received->value)
                ->setParameter('held', ReceptionState::Held->value)
                ->setParameter('id', $id)
                ->executeStatement();
            if (1 === (int) $updated) {
                $taken[] = $id;
            }
        }

        return $taken;
    }

    public function holding(string $source): array
    {
        return $this->bySource('held', ReceptionState::Held, 'held_since')[$source] ?? ['count' => 0, 'oldest' => null];
    }

    public function waiting(string $source): array
    {
        return $this->bySource('waiting', ReceptionState::Received, 'received_at')[$source] ?? ['count' => 0, 'oldest' => null];
    }

    /**
     * The receptions in one state, counted for every source at once: few rows are ever held or waiting, and the
     * health of each source asks in turn.
     *
     * @return array<string, array{count: int, oldest: ?\DateTimeImmutable}>
     */
    private function bySource(string $key, ReceptionState $state, string $since): array
    {
        return $this->readings->get($key, function () use ($state, $since): array {
            $rows = $this->connection->createQueryBuilder()
                ->select('source', 'COUNT(*) AS total', 'MIN('.$since.') AS oldest')->from($this->receptions)
                ->where('state = :state')
                ->groupBy('source')
                ->setParameter('state', $state->value)
                ->executeQuery()->fetchAllAssociative();
            $found = [];
            foreach ($rows as $row) {
                $found[self::str($row['source'])] = ['count' => self::int($row['total']), 'oldest' => null === $row['oldest'] ? null : self::time($row['oldest'])];
            }

            return $found;
        });
    }

    public function get(string $id): ?Reception
    {
        $row = $this->connection->createQueryBuilder()
            ->select('*')->from($this->receptions)->where('id = :id')->setParameter('id', $id)
            ->executeQuery()->fetchAssociative();

        return false === $row ? null : self::reception($row);
    }

    public function getEach(array $ids): array
    {
        $receptions = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->connection->createQueryBuilder()
                ->select('*')->from($this->receptions)->where('id IN (:ids)')->setParameter('ids', $chunk, ArrayParameterType::STRING)
                ->executeQuery()->fetchAllAssociative();
            foreach ($rows as $row) {
                $reception = self::reception($row);
                $receptions[$reception->id] = $reception;
            }
        }

        return $receptions;
    }

    public function original(string $source, ?string $externalId, string $fingerprint, string $by = 'either', ?\DateTimeImmutable $since = null): ?string
    {
        if ('external_id' === $by && null === $externalId) {
            return null;
        }

        $builder = $this->connection->createQueryBuilder()
            ->select('id')->from($this->receptions)
            ->where('source = :source')
            ->andWhere('state NOT IN (:excluded)')
            ->setParameter('source', $source)
            ->setParameter('excluded', [ReceptionState::Duplicate->value, ReceptionState::Rejected->value], ArrayParameterType::STRING)
            ->orderBy('received_at')
            ->setMaxResults(1);
        match (true) {
            'external_id' === $by => $builder->andWhere('external_id = :external')->setParameter('external', $externalId),
            'content' === $by || null === $externalId => $builder->andWhere('fingerprint = :fingerprint')->setParameter('fingerprint', $fingerprint),
            default => $builder->andWhere('(external_id = :external OR fingerprint = :fingerprint)')->setParameter('external', $externalId)->setParameter('fingerprint', $fingerprint),
        };
        if (null !== $since) {
            $builder->andWhere('received_at >= :since')->setParameter('since', StoredValue::at($since));
        }
        $id = $builder->executeQuery()->fetchOne();

        return false === $id ? null : self::str($id);
    }

    public function knows(string $source, string $externalId): bool
    {
        return false !== $this->connection->createQueryBuilder()
            ->select('1')->from($this->receptions)
            ->where('source = :source AND external_id = :external AND state <> :rejected')
            ->setParameter('source', $source)
            ->setParameter('external', $externalId)
            ->setParameter('rejected', ReceptionState::Rejected->value)
            ->setMaxResults(1)
            ->executeQuery()->fetchOne();
    }

    public function recordPoll(PollState $state): void
    {
        $this->readings->forget();
        $previous = $this->pollState($state->source);
        // Read again after the write below, not from what this read kept.
        $this->readings->forget();
        $row = [
            'polled_at' => StoredValue::at($state->polledAt),
            'found' => $state->found,
            'received' => $state->received,
            'error' => null === $state->error ? null : mb_substr($state->error, 0, 1000),
            'last_success_at' => null === $state->error ? StoredValue::at($state->polledAt) : StoredValue::at($previous?->lastSuccessAt),
        ];
        if (null === $previous) {
            $this->connection->insert($this->states, ['source' => $state->source] + $row);

            return;
        }
        $this->connection->update($this->states, $row, ['source' => $state->source]);
    }

    public function pollState(string $source): ?PollState
    {
        // One row per polled source: all of them at once.
        $rows = $this->readings->get('polls', function (): array {
            $rows = [];
            foreach ($this->connection->createQueryBuilder()->select('*')->from($this->states)->executeQuery()->fetchAllAssociative() as $row) {
                $rows[self::str($row['source'])] = $row;
            }

            return $rows;
        });
        $row = $rows[$source] ?? null;
        if (null === $row) {
            return null;
        }

        return new PollState(
            $source,
            self::time($row['polled_at']),
            self::int($row['found']),
            self::int($row['received']),
            self::nullable($row['error']),
            null === $row['last_success_at'] ? null : self::time($row['last_success_at']),
        );
    }

    public function recordAttempt(Attempt $attempt): void
    {
        $this->connection->insert($this->attempts, [
            'reception_id' => $attempt->receptionId,
            'started_at' => StoredValue::at($attempt->startedAt),
            'duration_ms' => $attempt->durationMs,
            'outcome' => $attempt->outcome->value,
            'error' => null === $attempt->error ? null : mb_substr($attempt->error, 0, 1000),
            'replay' => $attempt->replay,
            'operator' => $attempt->operator,
        ], ['replay' => Types::BOOLEAN]);
    }

    public function attempts(string $receptionId): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('*')->from($this->attempts)->where('reception_id = :id')->setParameter('id', $receptionId)
            ->orderBy('started_at')->addOrderBy('id')
            ->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row): Attempt => new Attempt(
            self::str($row['reception_id']),
            self::time($row['started_at']),
            self::int($row['duration_ms']),
            ReceptionState::from(self::str($row['outcome'])),
            self::nullable($row['error']),
            StoredValue::flag($row['replay']),
            self::nullable($row['operator']),
        ), $rows);
    }

    public function find(ReceptionQuery $query): array
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('*')->from($this->receptions)
            ->orderBy('received_at', 'DESC')->addOrderBy('id', 'DESC')
            ->setMaxResults($query->limit);
        if (null !== $query->source) {
            $builder->andWhere('source = :source')->setParameter('source', $query->source);
        }
        if ([] !== $query->states) {
            $builder->andWhere('state IN (:states)')->setParameter('states', array_map(static fn (ReceptionState $state): string => $state->value, $query->states), ArrayParameterType::STRING);
        }
        if (null !== $query->since) {
            $builder->andWhere('received_at >= :since')->setParameter('since', StoredValue::at($query->since));
        }

        return array_map(self::reception(...), $builder->executeQuery()->fetchAllAssociative());
    }

    public function counts(string $source, \DateTimeImmutable $since): array
    {
        // Every source over the same period at once: the health and the yard plan ask for each source in turn.
        $at = StoredValue::at($since);
        $counts = $this->readings->get('counts@'.$at, function () use ($at): array {
            $builder = $this->connection->createQueryBuilder()
                ->select('source', 'state', 'COUNT(*) AS total')->from($this->receptions)
                ->where('received_at >= :since')
                ->groupBy('source', 'state')
                ->setParameter('since', $at);
            if ([] !== $this->sources) {
                $builder->andWhere('source IN (:sources)')->setParameter('sources', $this->sources, ArrayParameterType::STRING);
            }
            $rows = $builder->executeQuery()->fetchAllAssociative();
            $counts = [];
            foreach ($rows as $row) {
                $counts[self::str($row['source'])][self::str($row['state'])] = self::int($row['total']);
            }

            return $counts;
        });

        return $counts[$source] ?? [];
    }

    public function perHour(\DateTimeImmutable $since): array
    {
        // Grouped by the database over the day's rows only: they are counted there, never brought back one by one.
        $platform = $this->connection->getDatabasePlatform();
        $hour = match (true) {
            $platform instanceof PostgreSQLPlatform => "TO_CHAR(received_at, 'YYYY-MM-DD HH24')",
            $platform instanceof AbstractMySQLPlatform => "DATE_FORMAT(received_at, '%Y-%m-%d %H')",
            default => 'SUBSTR(received_at, 1, 13)',
        };
        $builder = $this->connection->createQueryBuilder()
            ->select($hour.' AS bucket', 'COUNT(*) AS total', 'SUM(CASE WHEN state IN (:failed) THEN 1 ELSE 0 END) AS failed')
            ->from($this->receptions)
            ->where('received_at >= :since AND state <> :rejected')
            ->groupBy('bucket')
            ->setParameter('failed', [ReceptionState::Failed->value, ReceptionState::Quarantined->value], ArrayParameterType::STRING)
            ->setParameter('rejected', ReceptionState::Rejected->value)
            ->setParameter('since', StoredValue::at($since));
        if ([] !== $this->sources) {
            $builder->andWhere('source IN (:sources)')->setParameter('sources', $this->sources, ArrayParameterType::STRING);
        }

        $hours = [];
        foreach ($builder->executeQuery()->fetchAllAssociative() as $row) {
            $hours[self::str($row['bucket'])] = [self::int($row['total']), self::int($row['failed'])];
        }

        return $hours;
    }

    public function lastReceivedAt(string $source): ?\DateTimeImmutable
    {
        if (!\in_array($source, $this->sources, true)) {
            // One source at a time, on its index; kept for the request, which asks more than once.
            return $this->readings->get('last@'.$source, fn (): ?\DateTimeImmutable => $this->readLastReceivedAt($source));
        }

        // The shell's health asks for every configured source in turn: one query reads them all, each through its
        // own subquery so that it stays on the index by source (a GROUP BY would read every reception).
        return $this->readings->get('last', $this->readLastOfEach(...))[$source] ?? null;
    }

    /**
     * @return array<string, \DateTimeImmutable> by source, the sources that never received anything left out
     */
    private function readLastOfEach(): array
    {
        $one = \sprintf('SELECT MIN(source) AS source, MAX(received_at) AS last_at FROM %s WHERE source = ? AND state <> ?', $this->receptions);
        $parameters = [];
        foreach ($this->sources as $source) {
            $parameters[] = $source;
            $parameters[] = ReceptionState::Rejected->value;
        }
        $last = [];
        foreach ($this->connection->fetchAllAssociative(implode(' UNION ALL ', array_fill(0, \count($this->sources), $one)), $parameters) as $row) {
            if (null !== $row['source'] && null !== $row['last_at']) {
                $last[self::str($row['source'])] = self::time($row['last_at']);
            }
        }

        return $last;
    }

    private function readLastReceivedAt(string $source): ?\DateTimeImmutable
    {
        $last = $this->connection->createQueryBuilder()
            ->select('MAX(received_at)')->from($this->receptions)
            ->where('source = :source AND state NOT IN (:excluded)')
            ->setParameter('source', $source)
            ->setParameter('excluded', [ReceptionState::Rejected->value], ArrayParameterType::STRING)
            ->executeQuery()->fetchOne();

        return null === $last || false === $last ? null : self::time($last);
    }

    public function expiredContents(string $source, \DateTimeImmutable $before, int $limit = 500): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'content_path')->from($this->receptions)
            // A reception under lease keeps its content: its consumer is reading it.
            ->where('source = :source AND received_at < :before AND content_path IS NOT NULL AND state NOT IN (:busy)')
            ->setParameter('busy', [ReceptionState::Claimed->value, ReceptionState::Held->value], ArrayParameterType::STRING)
            ->setParameter('source', $source)
            ->setParameter('before', StoredValue::at($before))
            ->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();

        $contents = [];
        foreach ($rows as $row) {
            $contents[self::str($row['id'])] = self::str($row['content_path']);
        }

        return $contents;
    }

    public function forgetContents(array $ids): void
    {
        $this->readings->forget();
        if ([] === $ids) {
            return;
        }
        $this->connection->createQueryBuilder()
            ->update($this->receptions)->set('content_path', 'NULL')
            ->where('id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->executeStatement();
    }

    public function deleteBefore(string $source, \DateTimeImmutable $before): int
    {
        $this->readings->forget();
        $ids = $this->connection->createQueryBuilder()
            ->select('id')->from($this->receptions)
            ->where('source = :source AND received_at < :before AND content_path IS NULL AND state <> :held')
            ->setParameter('source', $source)
            ->setParameter('before', StoredValue::at($before))
            ->setParameter('held', ReceptionState::Held->value)
            ->executeQuery()->fetchFirstColumn();
        if ([] === $ids) {
            return 0;
        }

        return (int) $this->connection->transactional(function (Connection $connection) use ($ids): int {
            $connection->createQueryBuilder()->delete($this->attempts)->where('reception_id IN (:ids)')
                ->setParameter('ids', $ids, ArrayParameterType::STRING)->executeStatement();

            return (int) $connection->createQueryBuilder()->delete($this->receptions)->where('id IN (:ids)')
                ->setParameter('ids', $ids, ArrayParameterType::STRING)->executeStatement();
        });
    }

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
     * @param array<string, mixed> $row
     */
    private static function reception(array $row): Reception
    {
        $decoded = json_decode(self::str($row['metadata']), true);
        $metadata = [];
        foreach (\is_array($decoded) ? $decoded : [] as $key => $value) {
            $metadata[(string) $key] = self::str($value);
        }

        return new Reception(
            self::str($row['id']),
            self::str($row['source']),
            Channel::from(self::str($row['channel'])),
            ReceptionState::from(self::str($row['state'])),
            self::time($row['received_at']),
            self::nullable($row['external_id']),
            self::str($row['fingerprint']),
            self::int($row['size']),
            self::nullable($row['content_type']),
            self::nullable($row['content_path']),
            $metadata,
            self::nullable($row['verification']),
            self::nullable($row['error']),
            self::int($row['attempts']),
            null === $row['handled_at'] ? null : self::time($row['handled_at']),
            self::nullable($row['duplicate_of']),
            self::nullable($row['started'] ?? null),
            self::nullable($row['claimed_by'] ?? null),
            null === ($row['lease_until'] ?? null) ? null : self::time($row['lease_until']),
            null === ($row['held_until'] ?? null) ? null : self::time($row['held_until']),
            null === ($row['held_since'] ?? null) ? null : self::time($row['held_since']),
            self::nullable($row['held_reason'] ?? null),
        );
    }

    private static function time(mixed $value): \DateTimeImmutable
    {
        return StoredValue::time($value) ?? new \DateTimeImmutable('@0');
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function str(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function nullable(mixed $value): ?string
    {
        return null === $value ? null : self::str($value);
    }
}
