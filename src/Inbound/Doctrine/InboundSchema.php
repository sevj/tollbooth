<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;
use Tollbooth\Core\Doctrine\TollboothSchema;

/**
 * @internal
 */
final class InboundSchema extends TollboothSchema
{
    private const string TIME = UtcDateTimeImmutableType::NAME;

    public function receptions(): string
    {
        return $this->tablePrefix.'inbound_reception';
    }

    public function contents(): string
    {
        return $this->tablePrefix.'inbound_content';
    }

    public function attempts(): string
    {
        return $this->tablePrefix.'inbound_attempt';
    }

    public function states(): string
    {
        return $this->tablePrefix.'inbound_source_state';
    }

    protected function define(Schema $schema): void
    {
        $receptions = $schema->createTable($this->receptions());
        $receptions->addColumn('id', Types::STRING, ['length' => 26]);
        $receptions->addColumn('source', Types::STRING, ['length' => 64]);
        $receptions->addColumn('channel', Types::STRING, ['length' => 16]);
        $receptions->addColumn('state', Types::STRING, ['length' => 16]);
        $receptions->addColumn('received_at', self::TIME);
        $receptions->addColumn('external_id', Types::STRING, ['length' => 255, 'notnull' => false]);
        $receptions->addColumn('fingerprint', Types::STRING, ['length' => 64]);
        $receptions->addColumn('size', Types::BIGINT);
        $receptions->addColumn('content_type', Types::STRING, ['length' => 128, 'notnull' => false]);
        $receptions->addColumn('content_path', Types::STRING, ['length' => 255, 'notnull' => false]);
        $receptions->addColumn('metadata', Types::JSON);
        $receptions->addColumn('verification', Types::STRING, ['length' => 255, 'notnull' => false]);
        $receptions->addColumn('error', Types::TEXT, ['notnull' => false]);
        $receptions->addColumn('attempts', Types::INTEGER);
        $receptions->addColumn('handled_at', self::TIME, ['notnull' => false]);
        $receptions->addColumn('duplicate_of', Types::STRING, ['length' => 26, 'notnull' => false]);
        $receptions->addColumn('started', Types::STRING, ['length' => 190, 'notnull' => false]);
        $receptions->addColumn('claimed_by', Types::STRING, ['length' => 190, 'notnull' => false]);
        $receptions->addColumn('lease_until', self::TIME, ['notnull' => false]);
        $receptions->addColumn('held_until', self::TIME, ['notnull' => false]);
        $receptions->addColumn('held_since', self::TIME, ['notnull' => false]);
        $receptions->addColumn('held_reason', Types::TEXT, ['notnull' => false]);
        $receptions->setPrimaryKey(['id']);
        $receptions->addIndex(['source', 'received_at'], $this->receptions().'_by_source');
        $receptions->addIndex(['source', 'external_id'], $this->receptions().'_by_external');
        $receptions->addIndex(['source', 'fingerprint'], $this->receptions().'_by_fingerprint');
        $receptions->addIndex(['state', 'received_at'], $this->receptions().'_by_state');

        $attempts = $schema->createTable($this->attempts());
        $attempts->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $attempts->addColumn('reception_id', Types::STRING, ['length' => 26]);
        $attempts->addColumn('started_at', self::TIME);
        $attempts->addColumn('duration_ms', Types::INTEGER);
        $attempts->addColumn('outcome', Types::STRING, ['length' => 16]);
        $attempts->addColumn('error', Types::TEXT, ['notnull' => false]);
        $attempts->addColumn('replay', Types::BOOLEAN, ['default' => false]);
        $attempts->addColumn('operator', Types::STRING, ['length' => 190, 'notnull' => false]);
        $attempts->setPrimaryKey(['id']);
        $attempts->addIndex(['reception_id'], $this->attempts().'_by_reception');

        $contents = $schema->createTable($this->contents());
        $contents->addColumn('path', Types::STRING, ['length' => 255]);
        $contents->addColumn('content', Types::BLOB);
        $contents->addColumn('size', Types::INTEGER);
        $contents->setPrimaryKey(['path']);

        $states = $schema->createTable($this->states());
        $states->addColumn('source', Types::STRING, ['length' => 64]);
        $states->addColumn('polled_at', self::TIME);
        $states->addColumn('found', Types::INTEGER);
        $states->addColumn('received', Types::INTEGER);
        $states->addColumn('error', Types::TEXT, ['notnull' => false]);
        $states->addColumn('last_success_at', self::TIME, ['notnull' => false]);
        $attempts->addForeignKeyConstraint($this->receptions(), ['reception_id'], ['id'], ['onDelete' => 'CASCADE'], $this->attempts().'_reception');
    }

    protected function upgradeSteps(): array
    {
        return [$this->typedColumnsStep('0.33-typed-columns-inbound', [
            $this->receptions() => ['received_at' => self::EPOCH, 'metadata' => self::JSON, 'handled_at' => self::EPOCH, 'lease_until' => self::EPOCH],
            $this->attempts() => ['started_at' => self::EPOCH, 'replay' => self::FLAG],
            $this->states() => ['polled_at' => self::EPOCH, 'last_success_at' => self::EPOCH],
        ], [
            \sprintf('DELETE FROM %s WHERE reception_id NOT IN (SELECT id FROM %s)', $this->attempts(), $this->receptions()),
        ])];
    }
}
