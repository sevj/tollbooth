<?php

declare(strict_types=1);

namespace Tollbooth\Auth\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;
use Symfony\Contracts\Service\ResetInterface;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ManageableApiKeyProviderInterface;
use Tollbooth\Core\Doctrine\StoredValue;

/**
 * @internal
 */
final class DoctrineApiKeyStore implements ManageableApiKeyProviderInterface, ResetInterface
{
    private const array TYPES = [
        'scopes' => Types::JSON,
        'expires_at' => UtcDateTimeImmutableType::NAME,
        'allowed_ips' => Types::JSON,
        'created_at' => UtcDateTimeImmutableType::NAME,
        'test' => Types::BOOLEAN,
    ];

    private ApiKeySchema $schema;
    private string $table;

    /**
     * @var array<string, ?ApiKey>
     */
    private array $found = [];

    /**
     * Every key, once listed in this request: the consumers' names and the dashboard both ask.
     *
     * @var ?list<ApiKey>
     */
    private ?array $all = null;

    public function __construct(
        private readonly Connection $connection,
        string $tablePrefix = 'tollbooth_',
    ) {
        $this->schema = new ApiKeySchema($connection, $tablePrefix);
        $this->table = $this->schema->table();
    }

    public function find(string $id): ?ApiKey
    {
        if (!\array_key_exists($id, $this->found)) {
            $row = $this->connection->createQueryBuilder()
                ->select('*')
                ->from($this->table)
                ->where('id = :id')
                ->setParameter('id', $id)
                ->executeQuery()
                ->fetchAssociative();
            $this->found[$id] = false === $row ? null : $this->hydrate($row);
        }

        return $this->found[$id];
    }

    public function all(): iterable
    {
        return $this->all ??= $this->readAll();
    }

    /**
     * @return list<ApiKey>
     */
    private function readAll(): array
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->table)
            ->orderBy('name')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map($this->hydrate(...), $rows);
    }

    public function save(ApiKey $key): void
    {
        $row = [
            'name' => $key->name,
            'hash' => $key->hash,
            'scopes' => $key->scopes,
            'plan' => $key->plan,
            'expires_at' => $key->expiresAt,
            'allowed_ips' => $key->allowedIps,
            'created_at' => $key->createdAt ?? new \DateTimeImmutable(),
            'test' => $key->test,
            'api' => $key->api,
        ];

        if ($this->manages($key->id)) {
            $this->connection->update($this->table, $row, ['id' => $key->id], self::TYPES);
        } else {
            $this->connection->insert($this->table, ['id' => $key->id, ...$row], self::TYPES);
        }
        $this->found[$key->id] = $key;
        $this->all = null;
    }

    public function remove(string $id): void
    {
        $this->connection->delete($this->table, ['id' => $id]);
        $this->found[$id] = null;
        $this->all = null;
    }

    public function reset(): void
    {
        $this->found = [];
        $this->all = null;
    }

    public function manages(string $id): bool
    {
        return null !== $this->find($id);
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
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ApiKey
    {
        return new ApiKey(
            id: self::string($row['id'] ?? ''),
            name: self::string($row['name'] ?? ''),
            hash: self::string($row['hash'] ?? ''),
            scopes: self::list($row['scopes'] ?? '[]'),
            plan: null === ($row['plan'] ?? null) ? null : self::string($row['plan']),
            expiresAt: StoredValue::time($row['expires_at'] ?? null),
            allowedIps: self::list($row['allowed_ips'] ?? '[]'),
            createdAt: StoredValue::time($row['created_at'] ?? null),
            test: StoredValue::flag($row['test'] ?? false),
            api: null === ($row['api'] ?? null) || '' === $row['api'] ? null : self::string($row['api']),
        );
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        $decoded = \is_string($value) ? json_decode($value, true) : null;

        return \is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
