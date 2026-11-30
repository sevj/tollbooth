<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Tollbooth\Core\Doctrine\TollboothSchema;
use Tollbooth\Monitoring\LatencyHistogram;

/**
 * The calls keep `occurred_at` in epoch milliseconds and the aggregates their `minute` in epoch seconds:
 * they are the keys every monitoring query orders and buckets on, not dates shown as such.
 *
 * @internal
 */
final class MonitoringSchema extends TollboothSchema
{
    public function calls(): string
    {
        return $this->tablePrefix.'call';
    }

    public function minutes(): string
    {
        return $this->tablePrefix.'call_minute';
    }

    public function state(): string
    {
        return $this->tablePrefix.'state';
    }

    /**
     * @return list<string>
     */
    public static function latencyColumns(): array
    {
        return array_map(static fn (int $index): string => 'lat_'.$index, range(0, LatencyHistogram::buckets() - 1));
    }

    protected function define(Schema $schema): void
    {
        $calls = $schema->createTable($this->calls());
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
        $calls->addColumn('steps', Types::JSON);
        $calls->addColumn('limiters', Types::JSON, ['notnull' => false]);
        $calls->setPrimaryKey(['id']);
        $calls->addIndex(['minute'], $this->calls().'_by_minute');
        $calls->addIndex(['occurred_at'], $this->calls().'_by_time');
        $calls->addIndex(['endpoint', 'occurred_at'], $this->calls().'_by_endpoint');
        $calls->addIndex(['consumer_id', 'occurred_at'], $this->calls().'_by_consumer');

        $minutes = $schema->createTable($this->minutes());
        $minutes->addColumn('minute', Types::BIGINT);
        $minutes->addColumn('group_name', Types::STRING, ['length' => 64]);
        $minutes->addColumn('endpoint', Types::STRING, ['length' => 190]);
        $minutes->addColumn('consumer_id', Types::STRING, ['length' => 190]);
        $minutes->addColumn('consumer_name', Types::STRING, ['length' => 190]);
        foreach (['calls', 'client_errors', 'server_errors', 'throttled', ...self::latencyColumns()] as $counter) {
            $minutes->addColumn($counter, Types::INTEGER);
        }
        $minutes->addColumn('duration_sum', Types::FLOAT);
        $minutes->addColumn('duration_max', Types::FLOAT);
        $minutes->setPrimaryKey(['minute', 'group_name', 'endpoint', 'consumer_id']);
        $minutes->addIndex(['minute'], $this->minutes().'_by_minute');

        $state = $schema->createTable($this->state());
        $state->addColumn('name', Types::STRING, ['length' => 64]);
        $state->addColumn('value', Types::BIGINT);
        $state->setPrimaryKey(['name']);
    }

    protected function upgradeSteps(): array
    {
        return [$this->typedColumnsStep('0.33-typed-columns-monitoring', [
            $this->calls() => ['steps' => self::JSON, 'limiters' => self::JSON],
        ])];
    }
}
