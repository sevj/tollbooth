<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;
use Tollbooth\Core\Doctrine\TollboothSchema;

/**
 * @internal
 */
final class PlanSchema extends TollboothSchema
{
    public function table(): string
    {
        return $this->tablePrefix.'rate_limit_plan';
    }

    protected function define(Schema $schema): void
    {
        $table = $schema->createTable($this->table());
        $table->addColumn('name', Types::STRING, ['length' => 64]);
        $table->addColumn('limits', Types::JSON);
        $table->addColumn('is_default', Types::BOOLEAN, ['default' => false]);
        $table->addColumn('is_anonymous', Types::BOOLEAN, ['default' => false]);
        $table->addColumn('updated_at', UtcDateTimeImmutableType::NAME);
        $table->setPrimaryKey(['name']);
    }

    protected function upgradeSteps(): array
    {
        return [$this->typedColumnsStep('0.33-typed-columns-plans', [
            $this->table() => ['limits' => self::JSON, 'is_default' => self::FLAG, 'is_anonymous' => self::FLAG, 'updated_at' => self::EPOCH],
        ])];
    }
}
