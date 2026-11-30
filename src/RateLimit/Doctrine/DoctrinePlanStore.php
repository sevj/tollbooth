<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;
use Tollbooth\Core\Doctrine\StoredValue;
use Tollbooth\Core\Metadata\Limit;

/**
 * @internal
 *
 * @phpstan-import-type LimitArray from Limit
 *
 * @phpstan-type PlanSet array{plans: array<string, list<LimitArray>>, default: ?string, anonymous: ?string}
 */
final readonly class DoctrinePlanStore
{
    private PlanSchema $schema;
    private string $table;

    public function __construct(
        private Connection $connection,
        string $tablePrefix = 'tollbooth_',
    ) {
        $this->schema = new PlanSchema($connection, $tablePrefix);
        $this->table = $this->schema->table();
    }

    /**
     * @return PlanSet
     */
    public function read(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('name', 'limits', 'is_default', 'is_anonymous')
            ->from($this->table)
            ->orderBy('name')
            ->executeQuery()
            ->fetchAllAssociative();

        $set = ['plans' => [], 'default' => null, 'anonymous' => null];
        foreach ($rows as $row) {
            $name = \is_scalar($row['name'] ?? null) ? (string) $row['name'] : '';
            $limits = json_decode(\is_string($row['limits'] ?? null) ? $row['limits'] : '[]', true, 4, \JSON_THROW_ON_ERROR);
            $set['plans'][$name] = array_map(self::limit(...), array_values(\is_array($limits) ? $limits : []));
            if (StoredValue::flag($row['is_default'] ?? null)) {
                $set['default'] = $name;
            }
            if (StoredValue::flag($row['is_anonymous'] ?? null)) {
                $set['anonymous'] = $name;
            }
        }

        return $set;
    }

    /**
     * @param list<Limit> $limits
     */
    public function save(string $name, array $limits, bool $default = false, bool $anonymous = false): void
    {
        $this->connection->transactional(function (Connection $connection) use ($name, $limits, $default, $anonymous): void {
            if ($default) {
                $connection->executeStatement(\sprintf('UPDATE %s SET is_default = ? WHERE name <> ?', $this->table), [false, $name], [ParameterType::BOOLEAN, ParameterType::STRING]);
            }
            if ($anonymous) {
                $connection->executeStatement(\sprintf('UPDATE %s SET is_anonymous = ? WHERE name <> ?', $this->table), [false, $name], [ParameterType::BOOLEAN, ParameterType::STRING]);
            }

            $row = [
                'limits' => array_map(static fn (Limit $limit): array => $limit->toArray(), $limits),
                'is_default' => $default,
                'is_anonymous' => $anonymous,
                'updated_at' => new \DateTimeImmutable(),
            ];
            $types = ['limits' => Types::JSON, 'is_default' => Types::BOOLEAN, 'is_anonymous' => Types::BOOLEAN, 'updated_at' => UtcDateTimeImmutableType::NAME];
            if (false !== $connection->fetchOne(\sprintf('SELECT 1 FROM %s WHERE name = ?', $this->table), [$name])) {
                $connection->update($this->table, $row, ['name' => $name], $types);
            } else {
                $connection->insert($this->table, ['name' => $name, ...$row], $types);
            }
        });
    }

    public function remove(string $name): void
    {
        $this->connection->delete($this->table, ['name' => $name]);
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
     * @return LimitArray
     */
    private static function limit(mixed $limit): array
    {
        $limit = \is_array($limit) ? $limit : [];

        return [
            'name' => \is_string($limit['name'] ?? null) ? $limit['name'] : '',
            'limit' => \is_int($limit['limit'] ?? null) ? $limit['limit'] : 0,
            'window' => \is_int($limit['window'] ?? null) ? $limit['window'] : 0,
            'scope' => 'plan',
        ];
    }
}
