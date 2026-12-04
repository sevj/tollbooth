<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use PHPUnit\Framework\TestCase;
use Tollbooth\Auth\Doctrine\ApiKeySchema;
use Tollbooth\Auth\Doctrine\DoctrineApiKeyStore;
use Tollbooth\Core\Doctrine\TollboothSchema;
use Tollbooth\Inbound\Doctrine\DoctrineReceptionStore;
use Tollbooth\Inbound\Doctrine\InboundSchema;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;
use Tollbooth\Monitoring\Doctrine\MonitoringSchema;
use Tollbooth\RateLimit\Doctrine\DoctrinePlanStore;
use Tollbooth\RateLimit\Doctrine\PlanSchema;

final class TypedColumnsTest extends TestCase
{
    private const int RECEIVED = 1764496800;

    public function testAFreshInstallCreatesEveryTableAndRecordsTheConversions(): void
    {
        $connection = self::sqlite();

        foreach (self::schemas($connection) as $schema) {
            $schema->apply();
            self::assertSame([], $schema->pendingSql(), $schema::class);
        }

        self::assertSame(
            ['0.33-typed-columns-api-keys', '0.33-typed-columns-inbound', '0.33-typed-columns-monitoring', '0.33-typed-columns-plans'],
            $connection->fetchFirstColumn("SELECT step FROM switchyard_schema_version WHERE product = 'tollbooth' ORDER BY step"),
        );
    }

    public function testAnSqliteInstallIsConvertedWithItsRows(): void
    {
        $this->assertConverted(self::sqlite());
    }

    public function testAPostgresqlInstallIsConvertedWithItsRows(): void
    {
        $url = getenv('TOLLBOOTH_TEST_POSTGRES_URL');
        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('Set TOLLBOOTH_TEST_POSTGRES_URL to run the conversion on PostgreSQL.');
        }

        $connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            $connection->executeStatement('DROP TABLE '.$table.' CASCADE');
        }

        $this->assertConverted($connection);
    }

    private function assertConverted(Connection $connection): void
    {
        foreach (self::previousSchema()->toSql($connection->getDatabasePlatform()) as $statement) {
            $connection->executeStatement($statement);
        }
        $connection->insert('tollbooth_api_key', ['id' => 'k1', 'name' => 'Partner', 'hash' => 'h', 'scopes' => '["orders:read"]', 'plan' => 'gold', 'expires_at' => self::RECEIVED + 86400, 'allowed_ips' => '[]', 'created_at' => self::RECEIVED, 'test' => 1, 'api' => 'shop']);
        $connection->insert('tollbooth_rate_limit_plan', ['name' => 'gold', 'limits' => '[{"name":"minute","limit":100,"window":60,"scope":"plan"}]', 'is_default' => 1, 'is_anonymous' => 0, 'updated_at' => self::RECEIVED]);
        $connection->insert('tollbooth_call', ['id' => '01JDEMO0000000000000000001', 'occurred_at' => self::RECEIVED * 1000 + 250, 'minute' => self::RECEIVED, 'group_name' => 'shop', 'endpoint' => 'orders.list', 'method' => 'GET', 'path' => '/orders', 'status' => 200, 'duration' => 12.5, 'latency_bucket' => 2, 'consumer_id' => 'k1', 'consumer_name' => 'Partner', 'auth_method' => 'api_key', 'steps' => '{"handler":10.0}', 'limiters' => null]);
        $connection->insert('tollbooth_inbound_reception', ['id' => 'r1', 'source' => 'carrier', 'channel' => 'webhook', 'state' => 'handled', 'received_at' => self::RECEIVED, 'fingerprint' => 'f', 'size' => 12, 'metadata' => '{"event":"shipped"}', 'attempts' => 1, 'handled_at' => self::RECEIVED + 5, 'lease_until' => null]);
        $connection->insert('tollbooth_inbound_attempt', ['reception_id' => 'r1', 'started_at' => self::RECEIVED + 1, 'duration_ms' => 40, 'outcome' => 'handled', 'replay' => 1]);
        $connection->insert('tollbooth_inbound_attempt', ['reception_id' => 'gone', 'started_at' => self::RECEIVED, 'duration_ms' => 1, 'outcome' => 'failed', 'replay' => 0]);
        $connection->insert('tollbooth_inbound_source_state', ['source' => 'carrier', 'polled_at' => self::RECEIVED + 60, 'found' => 1, 'received' => 1, 'last_success_at' => self::RECEIVED + 60]);

        foreach (self::schemas($connection) as $schema) {
            $schema->apply();
            self::assertSame([], $schema->pendingSql(), $schema::class);
        }

        $key = new DoctrineApiKeyStore($connection)->find('k1');
        self::assertNotNull($key);
        self::assertSame(['orders:read'], $key->scopes);
        self::assertTrue($key->test);
        self::assertSame('2025-11-30T10:00:00+00:00', $key->createdAt?->format(\DATE_ATOM));
        self::assertSame('2025-12-01T10:00:00+00:00', $key->expiresAt?->format(\DATE_ATOM));

        $plans = new DoctrinePlanStore($connection)->read();
        self::assertSame('gold', $plans['default']);
        self::assertNull($plans['anonymous']);
        self::assertSame(100, $plans['plans']['gold'][0]['limit']);

        $call = new DoctrineCallStorage($connection)->find('01JDEMO0000000000000000001');
        self::assertNotNull($call);
        self::assertSame(self::RECEIVED * 1000 + 250, $call->occurredAt);
        self::assertSame(['handler' => 10.0], $call->steps);

        self::assertEquals([$call->id => $call], new DoctrineCallStorage($connection)->findEach([$call->id, 'gone']));

        $inbound = new DoctrineReceptionStore($connection);
        $reception = $inbound->get('r1');
        self::assertNotNull($reception);
        self::assertSame(['event' => 'shipped'], $reception->metadata);
        self::assertSame(self::RECEIVED, $reception->receivedAt->getTimestamp());
        self::assertSame(self::RECEIVED + 5, $reception->handledAt?->getTimestamp());
        self::assertEquals(['r1' => $reception], $inbound->getEach(['r1', 'gone']));
        $attempts = $inbound->attempts('r1');
        self::assertCount(1, $attempts);
        self::assertTrue($attempts[0]->replay);
        self::assertSame(self::RECEIVED + 1, $attempts[0]->startedAt->getTimestamp());
        self::assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM tollbooth_inbound_attempt'), 'The attempt of a pruned reception is gone.');
        self::assertSame(self::RECEIVED + 60, $inbound->pollState('carrier')?->lastSuccessAt?->getTimestamp());
        self::assertSame(1, $inbound->counts('carrier', new \DateTimeImmutable('@'.(self::RECEIVED - 1)))['handled'] ?? null);
    }

    /**
     * @return list<TollboothSchema>
     */
    private static function schemas(Connection $connection): array
    {
        return [new ApiKeySchema($connection), new PlanSchema($connection), new MonitoringSchema($connection), new InboundSchema($connection)];
    }

    private static function sqlite(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    /**
     * The tables as 0.32 created them.
     */
    private static function previousSchema(): Schema
    {
        $schema = new Schema();

        $keys = $schema->createTable('tollbooth_api_key');
        $keys->addColumn('id', Types::STRING, ['length' => 32]);
        $keys->addColumn('name', Types::STRING, ['length' => 190]);
        $keys->addColumn('hash', Types::STRING, ['length' => 128]);
        $keys->addColumn('scopes', Types::TEXT);
        $keys->addColumn('plan', Types::STRING, ['length' => 64, 'notnull' => false]);
        $keys->addColumn('expires_at', Types::BIGINT, ['notnull' => false]);
        $keys->addColumn('allowed_ips', Types::TEXT);
        $keys->addColumn('created_at', Types::BIGINT);
        $keys->addColumn('test', Types::SMALLINT, ['default' => 0]);
        $keys->addColumn('api', Types::STRING, ['length' => 190, 'notnull' => false]);
        $keys->setPrimaryKey(['id']);
        $keys->addUniqueIndex(['name'], 'tollbooth_api_key_name');

        $plans = $schema->createTable('tollbooth_rate_limit_plan');
        $plans->addColumn('name', Types::STRING, ['length' => 64]);
        $plans->addColumn('limits', Types::TEXT);
        $plans->addColumn('is_default', Types::SMALLINT, ['default' => 0]);
        $plans->addColumn('is_anonymous', Types::SMALLINT, ['default' => 0]);
        $plans->addColumn('updated_at', Types::BIGINT);
        $plans->setPrimaryKey(['name']);

        $calls = $schema->createTable('tollbooth_call');
        $calls->addColumn('id', Types::STRING, ['length' => 26]);
        $calls->addColumn('occurred_at', Types::BIGINT);
        $calls->addColumn('minute', Types::BIGINT);
        $calls->addColumn('group_name', Types::STRING, ['length' => 64]);
        $calls->addColumn('endpoint', Types::STRING, ['length' => 190]);
        $calls->addColumn('method', Types::STRING, ['length' => 10]);
        $calls->addColumn('path', Types::STRING, ['length' => 1024]);
        $calls->addColumn('status', Types::SMALLINT);
        $calls->addColumn('duration', Types::FLOAT);
        $calls->addColumn('latency_bucket', Types::SMALLINT);
        $calls->addColumn('consumer_id', Types::STRING, ['length' => 190]);
        $calls->addColumn('consumer_name', Types::STRING, ['length' => 190]);
        $calls->addColumn('auth_method', Types::STRING, ['length' => 16]);
        $calls->addColumn('ip', Types::STRING, ['length' => 45, 'notnull' => false]);
        $calls->addColumn('response_size', Types::INTEGER, ['notnull' => false]);
        $calls->addColumn('error', Types::STRING, ['length' => 255, 'notnull' => false]);
        $calls->addColumn('steps', Types::TEXT);
        $calls->addColumn('limiters', Types::TEXT, ['notnull' => false]);
        $calls->setPrimaryKey(['id']);
        $calls->addIndex(['minute'], 'tollbooth_call_by_minute');
        $calls->addIndex(['occurred_at'], 'tollbooth_call_by_time');
        $calls->addIndex(['endpoint', 'occurred_at'], 'tollbooth_call_by_endpoint');
        $calls->addIndex(['consumer_id', 'occurred_at'], 'tollbooth_call_by_consumer');

        $minutes = $schema->createTable('tollbooth_call_minute');
        $minutes->addColumn('minute', Types::BIGINT);
        $minutes->addColumn('group_name', Types::STRING, ['length' => 64]);
        $minutes->addColumn('endpoint', Types::STRING, ['length' => 190]);
        $minutes->addColumn('consumer_id', Types::STRING, ['length' => 190]);
        $minutes->addColumn('consumer_name', Types::STRING, ['length' => 190]);
        foreach (['calls', 'client_errors', 'server_errors', 'throttled', ...MonitoringSchema::latencyColumns()] as $counter) {
            $minutes->addColumn($counter, Types::INTEGER);
        }
        $minutes->addColumn('duration_sum', Types::FLOAT);
        $minutes->addColumn('duration_max', Types::FLOAT);
        $minutes->setPrimaryKey(['minute', 'group_name', 'endpoint', 'consumer_id']);
        $minutes->addIndex(['minute'], 'tollbooth_call_minute_by_minute');

        $state = $schema->createTable('tollbooth_state');
        $state->addColumn('name', Types::STRING, ['length' => 64]);
        $state->addColumn('value', Types::BIGINT);
        $state->setPrimaryKey(['name']);

        $receptions = $schema->createTable('tollbooth_inbound_reception');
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
        $receptions->addIndex(['source', 'received_at'], 'tollbooth_inbound_reception_by_source');
        $receptions->addIndex(['source', 'external_id'], 'tollbooth_inbound_reception_by_external');
        $receptions->addIndex(['source', 'fingerprint'], 'tollbooth_inbound_reception_by_fingerprint');
        $receptions->addIndex(['state', 'received_at'], 'tollbooth_inbound_reception_by_state');

        $attempts = $schema->createTable('tollbooth_inbound_attempt');
        $attempts->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $attempts->addColumn('reception_id', Types::STRING, ['length' => 26]);
        $attempts->addColumn('started_at', Types::BIGINT);
        $attempts->addColumn('duration_ms', Types::INTEGER);
        $attempts->addColumn('outcome', Types::STRING, ['length' => 16]);
        $attempts->addColumn('error', Types::TEXT, ['notnull' => false]);
        $attempts->addColumn('replay', Types::SMALLINT);
        $attempts->addColumn('operator', Types::STRING, ['length' => 190, 'notnull' => false]);
        $attempts->setPrimaryKey(['id']);
        $attempts->addIndex(['reception_id'], 'tollbooth_inbound_attempt_by_reception');

        $states = $schema->createTable('tollbooth_inbound_source_state');
        $states->addColumn('source', Types::STRING, ['length' => 64]);
        $states->addColumn('polled_at', Types::BIGINT);
        $states->addColumn('found', Types::INTEGER);
        $states->addColumn('received', Types::INTEGER);
        $states->addColumn('error', Types::TEXT, ['notnull' => false]);
        $states->addColumn('last_success_at', Types::BIGINT, ['notnull' => false]);
        $states->setPrimaryKey(['source']);

        return $schema;
    }
}
