<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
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
final readonly class DoctrineReceptionStore implements ReceptionStoreInterface
{
    private string $receptions;
    private string $attempts;
    private string $states;

    public function __construct(
        private Connection $connection,
        string $tablePrefix = 'tollbooth_',
    ) {
        $this->receptions = $tablePrefix.'inbound_reception';
        $this->attempts = $tablePrefix.'inbound_attempt';
        $this->states = $tablePrefix.'inbound_source_state';
    }

    public function add(Reception $reception): void
    {
        $this->connection->insert($this->receptions, [
            'id' => $reception->id,
            'source' => $reception->source,
            'channel' => $reception->channel->value,
            'state' => $reception->state->value,
            'received_at' => $reception->receivedAt->getTimestamp(),
            'external_id' => $reception->externalId,
            'fingerprint' => $reception->fingerprint,
            'size' => $reception->size,
            'content_type' => $reception->contentType,
            'content_path' => $reception->contentPath,
            'metadata' => json_encode($reception->metadata, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'verification' => $reception->verification,
            'error' => null === $reception->error ? null : mb_substr($reception->error, 0, 1000),
            'attempts' => $reception->attempts,
            'handled_at' => $reception->handledAt?->getTimestamp(),
            'duplicate_of' => $reception->duplicateOf,
            'started' => $reception->started,
            'claimed_by' => $reception->claimedBy,
            'lease_until' => $reception->leaseUntil?->getTimestamp(),
        ]);
    }

    public function save(Reception $reception): void
    {
        $this->connection->update($this->receptions, [
            'state' => $reception->state->value,
            'error' => null === $reception->error ? null : mb_substr($reception->error, 0, 1000),
            'attempts' => $reception->attempts,
            'handled_at' => $reception->handledAt?->getTimestamp(),
            'content_path' => $reception->contentPath,
            'started' => $reception->started,
            'metadata' => json_encode($reception->metadata, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            'claimed_by' => $reception->claimedBy,
            'lease_until' => $reception->leaseUntil?->getTimestamp(),
        ], ['id' => $reception->id]);
    }

    public function claim(string $source, string $consumer, int $limit, \DateTimeImmutable $leaseUntil, \DateTimeImmutable $now): array
    {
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
            ->setParameter('until', $leaseUntil->getTimestamp(), ParameterType::INTEGER)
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
            ->setParameter('until', $leaseUntil->getTimestamp(), ParameterType::INTEGER)
            ->setParameter('consumer', $consumer)
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->executeStatement();
    }

    public function release(string $consumer): int
    {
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
        return (int) $this->connection->createQueryBuilder()
            ->update($this->receptions)
            ->set('state', ':received')->set('claimed_by', 'NULL')->set('lease_until', 'NULL')
            ->where('state = :claimed AND lease_until < :now')
            ->setParameter('received', ReceptionState::Received->value)
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->setParameter('now', $now->getTimestamp(), ParameterType::INTEGER)
            ->executeStatement();
    }

    public function waiting(string $source): array
    {
        $row = $this->connection->createQueryBuilder()
            ->select('COUNT(*) AS total', 'MIN(received_at) AS oldest')->from($this->receptions)
            ->where('source = :source AND state = :received')
            ->setParameter('source', $source)
            ->setParameter('received', ReceptionState::Received->value)
            ->executeQuery()->fetchAssociative();
        $oldest = \is_array($row) ? ($row['oldest'] ?? null) : null;

        return [
            'count' => \is_array($row) ? self::int($row['total'] ?? 0) : 0,
            'oldest' => null === $oldest ? null : new \DateTimeImmutable('@'.self::int($oldest)),
        ];
    }

    public function get(string $id): ?Reception
    {
        $row = $this->connection->createQueryBuilder()
            ->select('*')->from($this->receptions)->where('id = :id')->setParameter('id', $id)
            ->executeQuery()->fetchAssociative();

        return false === $row ? null : self::reception($row);
    }

    public function original(string $source, ?string $externalId, string $fingerprint): ?string
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('id')->from($this->receptions)
            ->where('source = :source')
            ->andWhere('state NOT IN (:excluded)')
            ->setParameter('source', $source)
            ->setParameter('excluded', [ReceptionState::Duplicate->value, ReceptionState::Rejected->value], ArrayParameterType::STRING)
            ->orderBy('received_at')
            ->setMaxResults(1);
        if (null !== $externalId) {
            $builder->andWhere('(external_id = :external OR fingerprint = :fingerprint)')->setParameter('external', $externalId);
        } else {
            $builder->andWhere('fingerprint = :fingerprint');
        }
        $id = $builder->setParameter('fingerprint', $fingerprint)->executeQuery()->fetchOne();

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
        $previous = $this->pollState($state->source);
        $row = [
            'polled_at' => $state->polledAt->getTimestamp(),
            'found' => $state->found,
            'received' => $state->received,
            'error' => null === $state->error ? null : mb_substr($state->error, 0, 1000),
            'last_success_at' => null === $state->error ? $state->polledAt->getTimestamp() : $previous?->lastSuccessAt?->getTimestamp(),
        ];
        if (null === $previous) {
            $this->connection->insert($this->states, ['source' => $state->source] + $row);

            return;
        }
        $this->connection->update($this->states, $row, ['source' => $state->source]);
    }

    public function pollState(string $source): ?PollState
    {
        $row = $this->connection->createQueryBuilder()
            ->select('*')->from($this->states)->where('source = :source')->setParameter('source', $source)
            ->executeQuery()->fetchAssociative();
        if (false === $row) {
            return null;
        }

        return new PollState(
            $source,
            new \DateTimeImmutable('@'.self::int($row['polled_at'])),
            self::int($row['found']),
            self::int($row['received']),
            self::nullable($row['error']),
            null === $row['last_success_at'] ? null : new \DateTimeImmutable('@'.self::int($row['last_success_at'])),
        );
    }

    public function recordAttempt(Attempt $attempt): void
    {
        $this->connection->insert($this->attempts, [
            'reception_id' => $attempt->receptionId,
            'started_at' => $attempt->startedAt->getTimestamp(),
            'duration_ms' => $attempt->durationMs,
            'outcome' => $attempt->outcome->value,
            'error' => null === $attempt->error ? null : mb_substr($attempt->error, 0, 1000),
            'replay' => $attempt->replay ? 1 : 0,
            'operator' => $attempt->operator,
        ]);
    }

    public function attempts(string $receptionId): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('*')->from($this->attempts)->where('reception_id = :id')->setParameter('id', $receptionId)
            ->orderBy('started_at')->addOrderBy('id')
            ->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row): Attempt => new Attempt(
            self::str($row['reception_id']),
            new \DateTimeImmutable('@'.self::int($row['started_at'])),
            self::int($row['duration_ms']),
            ReceptionState::from(self::str($row['outcome'])),
            self::nullable($row['error']),
            1 === self::int($row['replay']),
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
            $builder->andWhere('received_at >= :since')->setParameter('since', $query->since->getTimestamp(), ParameterType::INTEGER);
        }

        return array_map(self::reception(...), $builder->executeQuery()->fetchAllAssociative());
    }

    public function counts(string $source, \DateTimeImmutable $since): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('state', 'COUNT(*) AS total')->from($this->receptions)
            ->where('source = :source AND received_at >= :since')
            ->groupBy('state')
            ->setParameter('source', $source)
            ->setParameter('since', $since->getTimestamp(), ParameterType::INTEGER)
            ->executeQuery()->fetchAllAssociative();

        $counts = [];
        foreach ($rows as $row) {
            $counts[self::str($row['state'])] = self::int($row['total']);
        }

        return $counts;
    }

    public function lastReceivedAt(string $source): ?\DateTimeImmutable
    {
        $last = $this->connection->createQueryBuilder()
            ->select('MAX(received_at)')->from($this->receptions)
            ->where('source = :source AND state NOT IN (:excluded)')
            ->setParameter('source', $source)
            ->setParameter('excluded', [ReceptionState::Rejected->value], ArrayParameterType::STRING)
            ->executeQuery()->fetchOne();

        return null === $last || false === $last ? null : new \DateTimeImmutable('@'.self::int($last));
    }

    public function expiredContents(string $source, \DateTimeImmutable $before, int $limit = 500): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'content_path')->from($this->receptions)
            // A reception under lease keeps its content: its consumer is reading it.
            ->where('source = :source AND received_at < :before AND content_path IS NOT NULL AND state <> :claimed')
            ->setParameter('claimed', ReceptionState::Claimed->value)
            ->setParameter('source', $source)
            ->setParameter('before', $before->getTimestamp(), ParameterType::INTEGER)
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
        $ids = $this->connection->createQueryBuilder()
            ->select('id')->from($this->receptions)
            ->where('source = :source AND received_at < :before AND content_path IS NULL')
            ->setParameter('source', $source)
            ->setParameter('before', $before->getTimestamp(), ParameterType::INTEGER)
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

    public function schema(): Schema
    {
        $schema = new Schema();

        $receptions = $schema->createTable($this->receptions);
        $receptions->addColumn('id', Types::STRING, ['length' => 26]);
        $receptions->addColumn('source', Types::STRING, ['length' => 64]);
        $receptions->addColumn('channel', Types::STRING, ['length' => 16]);
        $receptions->addColumn('state', Types::STRING, ['length' => 16]);
        $receptions->addColumn('received_at', Types::BIGINT);
        $receptions->addColumn('external_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $receptions->addColumn('fingerprint', Types::STRING, ['length' => 64]);
        $receptions->addColumn('size', Types::BIGINT);
        $receptions->addColumn('content_type', Types::STRING, ['length' => 128, 'notnull' => false]);
        $receptions->addColumn('content_path', Types::STRING, ['length' => 255, 'notnull' => false]);
        $receptions->addColumn('metadata', Types::TEXT);
        $receptions->addColumn('verification', Types::STRING, ['length' => 255, 'notnull' => false]);
        $receptions->addColumn('error', Types::TEXT, ['notnull' => false]);
        $receptions->addColumn('attempts', Types::INTEGER);
        $receptions->addColumn('handled_at', Types::BIGINT, ['notnull' => false]);
        $receptions->addColumn('duplicate_of', Types::STRING, ['length' => 26, 'notnull' => false]);
        $receptions->addColumn('started', Types::STRING, ['length' => 190, 'notnull' => false]);
        $receptions->addColumn('claimed_by', Types::STRING, ['length' => 190, 'notnull' => false]);
        $receptions->addColumn('lease_until', Types::BIGINT, ['notnull' => false]);
        $receptions->setPrimaryKey(['id']);
        $receptions->addIndex(['source', 'received_at'], $this->receptions.'_by_source');
        $receptions->addIndex(['source', 'external_id'], $this->receptions.'_by_external');
        $receptions->addIndex(['source', 'fingerprint'], $this->receptions.'_by_fingerprint');
        $receptions->addIndex(['state', 'received_at'], $this->receptions.'_by_state');

        $attempts = $schema->createTable($this->attempts);
        $attempts->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $attempts->addColumn('reception_id', Types::STRING, ['length' => 26]);
        $attempts->addColumn('started_at', Types::BIGINT);
        $attempts->addColumn('duration_ms', Types::INTEGER);
        $attempts->addColumn('outcome', Types::STRING, ['length' => 16]);
        $attempts->addColumn('error', Types::TEXT, ['notnull' => false]);
        $attempts->addColumn('replay', Types::SMALLINT);
        $attempts->addColumn('operator', Types::STRING, ['length' => 190, 'notnull' => false]);
        $attempts->setPrimaryKey(['id']);
        $attempts->addIndex(['reception_id'], $this->attempts.'_by_reception');

        $states = $schema->createTable($this->states);
        $states->addColumn('source', Types::STRING, ['length' => 64]);
        $states->addColumn('polled_at', Types::BIGINT);
        $states->addColumn('found', Types::INTEGER);
        $states->addColumn('received', Types::INTEGER);
        $states->addColumn('error', Types::TEXT, ['notnull' => false]);
        $states->addColumn('last_success_at', Types::BIGINT, ['notnull' => false]);
        $states->setPrimaryKey(['source']);

        return $schema;
    }

    public function setupSql(): array
    {
        $manager = $this->connection->createSchemaManager();
        $platform = $this->connection->getDatabasePlatform();
        $comparator = $manager->createComparator();
        $sql = [];
        foreach ($this->schema()->getTables() as $table) {
            if (!$manager->tablesExist([$table->getName()])) {
                $sql = [...$sql, ...$platform->getCreateTableSQL($table)];
                continue;
            }

            $diff = $comparator->compareTables($manager->introspectTable($table->getName()), $table);
            if (!$diff->isEmpty()) {
                $sql = [...$sql, ...$platform->getAlterTableSQL($diff)];
            }
        }

        return $sql;
    }

    public function setup(): array
    {
        $sql = $this->setupSql();
        foreach ($sql as $statement) {
            $this->connection->executeStatement($statement);
        }

        return $sql;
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
            new \DateTimeImmutable('@'.self::int($row['received_at'])),
            self::nullable($row['external_id']),
            self::str($row['fingerprint']),
            self::int($row['size']),
            self::nullable($row['content_type']),
            self::nullable($row['content_path']),
            $metadata,
            self::nullable($row['verification']),
            self::nullable($row['error']),
            self::int($row['attempts']),
            null === $row['handled_at'] ? null : new \DateTimeImmutable('@'.self::int($row['handled_at'])),
            self::nullable($row['duplicate_of']),
            self::nullable($row['started'] ?? null),
            self::nullable($row['claimed_by'] ?? null),
            null === ($row['lease_until'] ?? null) ? null : new \DateTimeImmutable('@'.self::int($row['lease_until'])),
        );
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
