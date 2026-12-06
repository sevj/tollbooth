<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Storage;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tollbooth\Inbound\Channel;
use Tollbooth\Inbound\Doctrine\DoctrineReceptionStore;
use Tollbooth\Inbound\Doctrine\InboundSchema;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionState;

final class ReceptionReadingsTest extends TestCase
{
    private QueryCounter $queries;

    private Connection $connection;

    private DoctrineReceptionStore $store;

    protected function setUp(): void
    {
        $this->queries = new QueryCounter();
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], new Configuration()->setMiddlewares([new Middleware($this->queries)]));
        new InboundSchema($this->connection, 'tollbooth_')->apply();
        $this->store = new DoctrineReceptionStore($this->connection, 'tollbooth_', ['carrier', 'warehouse']);
    }

    public function testReadsEverySourceAtOnceThenAgainAfterAWrite(): void
    {
        $since = new \DateTimeImmutable('-1 day');
        $this->add('r1', 'carrier', ReceptionState::Handled);
        $this->add('r2', 'carrier', ReceptionState::Failed);
        $this->add('r3', 'warehouse', ReceptionState::Held);
        $this->queries->count = 0;

        self::assertSame(['failed' => 1, 'handled' => 1], $this->sorted($this->store->counts('carrier', $since)));
        self::assertSame(['held' => 1], $this->store->counts('warehouse', $since));
        self::assertSame([], $this->store->counts('mailroom', $since));
        self::assertSame(1, $this->store->holding('warehouse')['count']);
        self::assertSame(0, $this->store->holding('carrier')['count']);
        self::assertSame(2, $this->queries->count, 'One query for the counts of every source, one for the held receptions.');

        $this->add('r4', 'warehouse', ReceptionState::Handled);

        self::assertSame(['handled' => 1, 'held' => 1], $this->sorted($this->store->counts('warehouse', $since)), 'A write forgets what was read.');
    }

    public function testTheLastReceptionOfEverySourceIsReadInOneQuery(): void
    {
        $this->add('r1', 'carrier', ReceptionState::Handled);
        $this->add('r2', 'carrier', ReceptionState::Rejected);
        $this->queries->count = 0;

        self::assertNotNull($this->store->lastReceivedAt('carrier'));
        self::assertNull($this->store->lastReceivedAt('warehouse'), 'Nothing received yet.');
        self::assertNull($this->store->lastReceivedAt('mailroom'), 'Not configured: read on its own.');
        self::assertSame(2, $this->queries->count, 'One query for the configured sources, one for the other.');

        $this->store->reset();
        $this->queries->count = 0;
        $this->add('r3', 'warehouse', ReceptionState::Rejected);
        self::assertNull($this->store->lastReceivedAt('warehouse'), 'A rejected reception is not a reception.');
    }

    private function add(string $id, string $source, ReceptionState $state): void
    {
        $now = new \DateTimeImmutable();
        $this->store->add(new Reception($id, $source, Channel::Webhook, $state, $now, null, 'fp-'.$id, 10, null, null, heldSince: ReceptionState::Held === $state ? $now : null));
    }

    /**
     * @param array<string, int> $counts
     *
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}

final class QueryCounter extends AbstractLogger
{
    public int $count = 0;

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if (str_starts_with((string) $message, 'Executing')) {
            ++$this->count;
        }
    }
}
