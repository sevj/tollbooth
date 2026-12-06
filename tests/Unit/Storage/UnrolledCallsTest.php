<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Storage;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use PHPUnit\Framework\TestCase;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;

final class UnrolledCallsTest extends TestCase
{
    public function testTwoWindowsOfOneGroupReadItsLastSecondsOnce(): void
    {
        $queries = new QueryCounter();
        $storage = new DoctrineCallStorage(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new Configuration()->setMiddlewares([new Middleware($queries)])));
        $storage->setup();
        $from = 1_795_600_800;
        $this->call($storage, $from + 60);
        $storage->rollup($from + 3600);
        $this->call($storage, $from + 3590);
        $filter = new CallQuery(group: 'shop');

        self::assertSame(2, $storage->totals($from, $from + 3600, 'endpoint', $filter)[0]->calls);
        $queries->count = 0;
        self::assertSame(2, $storage->totals($from - 86_400, $from + 3600, 'endpoint', $filter)[0]->calls);
        self::assertSame(1, $queries->count, 'The longer window reads its minutes only: the calls not yet folded are the same.');

        $queries->count = 0;
        $storage->totals($from - 86_400, $from + 3600, 'endpoint', $filter);
        self::assertSame(0, $queries->count, 'The same window asked twice is read once.');

        $this->call($storage, $from + 3595);
        self::assertSame(3, $storage->totals($from, $from + 3600, 'endpoint', $filter)[0]->calls, 'A new call is counted.');
    }

    private function call(DoctrineCallStorage $storage, int $at): void
    {
        $storage->record(new CallRecord(CallRecord::newId($at * 1000), $at * 1000, 'get_thing', 'shop', 'GET', '/things', 200, 10.0, 'acme', 'acme', 'api_key'));
    }
}
