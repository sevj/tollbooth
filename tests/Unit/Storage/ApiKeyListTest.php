<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Storage;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use PHPUnit\Framework\TestCase;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\Doctrine\DoctrineApiKeyStore;

final class ApiKeyListTest extends TestCase
{
    public function testTheKeysAreListedOnceUntilAWrite(): void
    {
        $queries = new QueryCounter();
        $store = new DoctrineApiKeyStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new Configuration()->setMiddlewares([new Middleware($queries)])));
        $store->setup();
        $store->save(new ApiKey('webshop00001', 'web-shop', 'h', createdAt: new \DateTimeImmutable()));
        $queries->count = 0;

        self::assertCount(1, [...$store->all()]);
        self::assertCount(1, [...$store->all()]);
        self::assertSame(1, $queries->count, 'The consumers\' names and the dashboard list the keys once.');

        $store->save(new ApiKey('legacy000001', 'legacy-erp', 'h', createdAt: new \DateTimeImmutable()));
        self::assertCount(2, [...$store->all()], 'A write forgets the list.');

        $store->reset();
        $queries->count = 0;
        $store->all();
        self::assertSame(1, $queries->count, 'A new request lists them again.');
    }
}
