<?php

declare(strict_types=1);

namespace Tollbooth\Auth\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;
use Tollbooth\Core\Doctrine\TollboothSchema;

/**
 * @internal
 */
final class ApiKeySchema extends TollboothSchema
{
    public function table(): string
    {
        return $this->tablePrefix.'api_key';
    }

    protected function define(Schema $schema): void
    {
        $table = $schema->createTable($this->table());
        $table->addColumn('id', Types::STRING, ['length' => 32]);
        $table->addColumn('name', Types::STRING, ['length' => 190]);
        $table->addColumn('hash', Types::STRING, ['length' => 128]);
        $table->addColumn('scopes', Types::JSON);
        $table->addColumn('plan', Types::STRING, ['length' => 64, 'notnull' => false]);
        $table->addColumn('expires_at', UtcDateTimeImmutableType::NAME, ['notnull' => false]);
        $table->addColumn('allowed_ips', Types::JSON);
        $table->addColumn('created_at', UtcDateTimeImmutableType::NAME);
        $table->addColumn('test', Types::BOOLEAN, ['default' => false]);
        $table->addColumn('api', Types::STRING, ['length' => 190, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['name'], $this->table().'_name');
    }

    protected function upgradeSteps(): array
    {
        return [$this->typedColumnsStep('0.33-typed-columns-api-keys', [
            $this->table() => ['scopes' => self::JSON, 'expires_at' => self::EPOCH, 'allowed_ips' => self::JSON, 'created_at' => self::EPOCH, 'test' => self::FLAG],
        ])];
    }
}
