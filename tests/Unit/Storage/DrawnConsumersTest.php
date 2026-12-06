<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Storage;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Link\LinkActivity;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\Suite\TollboothLinks;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;

final class DrawnConsumersTest extends TestCase
{
    public function testTheYardPlanReadsOnlyTheConsumersItDraws(): void
    {
        $storage = new DoctrineCallStorage(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $storage->setup();
        $now = time();
        foreach (['webshop' => 200, 'anonymous-1' => 200, 'anonymous-2' => 200, 'mobile' => 503] as $consumer => $status) {
            $at = ($now - 60) * 1000;
            $storage->record(new CallRecord(CallRecord::newId($at), $at, 'list_products', 'shop', 'GET', '/products', $status, 10.0, $consumer, $consumer, 'api_key'));
        }

        self::assertSame(['webshop'], array_keys($storage->lastCallTimes('shop', ($now - 3600) * 1000, consumers: ['webshop'])));
        self::assertSame([], $storage->lastCallTimes('shop', ($now - 3600) * 1000, consumers: []));
        self::assertSame(['mobile'], array_map(static fn ($stats): string => $stats->key, $storage->consumerTotals(['mobile'], $now - 3600, $now + 1, 'shop')));

        $links = new TollboothLinks(['shop'], ['webshop' => ['end' => 'system:web_shop', 'api' => 'shop'], 'mobile' => ['end' => 'system:mobile_app', 'api' => 'shop']], calls: $storage);
        $activity = iterator_to_array($links->activity(new \DateTimeImmutable('-1 hour')), false);
        $byLink = [];
        foreach ($activity as $one) {
            self::assertInstanceOf(LinkActivity::class, $one);
            $byLink[$one->link->key()] = [$one->count, $one->failed, null !== $one->lastFailedAt];
        }
        ksort($byLink);

        self::assertSame([
            'system:mobile_app|delivers|tollbooth:api:shop' => [1, 1, true],
            'system:web_shop|delivers|tollbooth:api:shop' => [1, 0, false],
        ], $byLink, 'The anonymous consumers are not read: no link draws them.');
    }

    public function testTheKeysOfAnApiReadTheTrafficOfTheKeysOnly(): void
    {
        $storage = new DoctrineCallStorage(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $storage->setup();
        $at = (time() - 60) * 1000;
        foreach (['webshop', 'webshop', 'anonymous-1'] as $consumer) {
            $storage->record(new CallRecord(CallRecord::newId($at), $at, 'list_products', 'shop', 'GET', '/products', 200, 10.0, $consumer, $consumer, 'api_key'));
        }
        $keys = $this->createStub(ListableApiKeyProviderInterface::class);
        $keys->method('all')->willReturn([new ApiKey('webshop', 'web-shop', 'h', api: 'shop'), new ApiKey('mobile', 'mobile', 'h', api: 'shop')]);

        $rows = new ConsumerDirectory($storage, $keys)->keysOf('shop');

        self::assertSame([['webshop', 2], ['mobile', 0]], array_map(static fn (array $row): array => [$row['id'], $row['calls']], $rows));
    }
}
