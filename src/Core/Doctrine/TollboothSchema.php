<?php

declare(strict_types=1);

namespace Tollbooth\Core\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Switchyard\Kit\Schema\DbalSchemaProvider;
use Switchyard\Kit\Schema\UpgradeStep;

/**
 * @internal
 */
abstract class TollboothSchema extends DbalSchemaProvider
{
    public const string EPOCH = 'epoch';
    public const string FLAG = 'flag';
    public const string JSON = 'json';

    public function __construct(Connection $connection, protected readonly string $tablePrefix = 'tollbooth_')
    {
        parent::__construct($connection);
    }

    final public function product(): string
    {
        return 'tollbooth';
    }

    /**
     * @param array<string, array<string, self::EPOCH|self::FLAG|self::JSON>> $columns by table, then column
     * @param list<string>                                                    $before  statements run first, such as the removal of orphan rows
     */
    final protected function typedColumnsStep(string $name, array $columns, array $before = []): UpgradeStep
    {
        return new UpgradeStep($name, [], static function (Connection $connection) use ($columns, $before): iterable {
            $manager = $connection->createSchemaManager();
            $platform = $connection->getDatabasePlatform();
            $existing = array_filter($columns, static fn (string $table): bool => $manager->tablesExist([$table]), \ARRAY_FILTER_USE_KEY);
            if ([] === $existing) {
                return;
            }

            yield from $before;

            if ($platform instanceof AbstractMySQLPlatform) {
                yield "SET time_zone = '+00:00'";
            }

            foreach ($existing as $table => $changes) {
                foreach ($changes as $column => $kind) {
                    yield from match (true) {
                        $platform instanceof PostgreSQLPlatform => self::postgresql($table, $column, $kind),
                        $platform instanceof AbstractMySQLPlatform => self::mysql($table, $column, $kind),
                        $platform instanceof SQLitePlatform => self::sqlite($table, $column, $kind),
                        default => [],
                    };
                }
            }
        });
    }

    /**
     * @return list<string>
     */
    private static function postgresql(string $table, string $column, string $kind): array
    {
        $using = match ($kind) {
            self::EPOCH => \sprintf("TIMESTAMP(0) WITHOUT TIME ZONE USING to_timestamp(%s) AT TIME ZONE 'UTC'", $column),
            self::FLAG => \sprintf('BOOLEAN USING %s <> 0', $column),
            default => \sprintf('JSON USING %s::json', $column),
        };

        return [\sprintf('ALTER TABLE %s ALTER COLUMN %s DROP DEFAULT, ALTER COLUMN %2$s TYPE %s', $table, $column, $using)];
    }

    /**
     * @return list<string>
     */
    private static function mysql(string $table, string $column, string $kind): array
    {
        return match ($kind) {
            self::EPOCH => [
                \sprintf('ALTER TABLE %s ADD %s_utc DATETIME NULL', $table, $column),
                \sprintf('UPDATE %s SET %s_utc = FROM_UNIXTIME(%2$s) WHERE %2$s IS NOT NULL', $table, $column),
                \sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column),
                \sprintf('ALTER TABLE %s CHANGE %s_utc %2$s DATETIME NULL', $table, $column),
            ],
            self::FLAG => [\sprintf('ALTER TABLE %s MODIFY %s TINYINT(1) NOT NULL', $table, $column)],
            default => [\sprintf('ALTER TABLE %s MODIFY %s JSON NULL', $table, $column)],
        };
    }

    /**
     * @return list<string>
     */
    private static function sqlite(string $table, string $column, string $kind): array
    {
        return self::EPOCH === $kind
            ? [\sprintf("UPDATE %s SET %s = datetime(%2\$s, 'unixepoch') WHERE %2\$s IS NOT NULL", $table, $column)]
            : [];
    }
}
