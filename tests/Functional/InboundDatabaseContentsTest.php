<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Tollbooth\Inbound\Pruner;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Storage\ContentStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

/**
 * A source with `contents: database` keeps what it receives in a table next to its receptions.
 */
final class InboundDatabaseContentsTest extends FunctionalTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory()]);
        RecordingHandler::$handled = [];
        RecordingHandler::$failing = false;
        RecordingHandler::$retryLater = null;
        $this->client = self::createClient(['environment' => 'inbound', 'debug' => false]);
        $this->client->disableReboot();
        $this->store()->setup();
    }

    #[Test]
    public function aSourceCanKeepItsContentsInTheDatabase(): void
    {
        $this->client->request('POST', '/hooks/stored', server: ['CONTENT_TYPE' => 'application/json'], content: '{"id":7,"name":"Gentilly"}');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());

        $reception = $this->store()->get($this->receptionId());
        self::assertNotNull($reception);
        self::assertSame(ReceptionState::Handled, $reception->state);
        self::assertStringStartsWith('database:stored/', (string) $reception->contentPath);
        self::assertSame([['id' => $reception->id, 'source' => 'stored', 'content' => '{"id":7,"name":"Gentilly"}']], RecordingHandler::$handled, 'the handler reads it as from a file');
        self::assertSame('{"id":7,"name":"Gentilly"}', $this->connection()->fetchOne('SELECT content FROM tollbooth_inbound_content WHERE path = ?', [$reception->contentPath]));
        self::assertFalse(is_dir(TestKernel::inboundDirectory().'/stored'), 'nothing in the inbound folder');
    }

    #[Test]
    public function aContentInTheDatabaseIsReplayedThenPrunedWithItsSource(): void
    {
        RecordingHandler::$failing = true;
        $this->client->request('POST', '/hooks/stored', server: ['CONTENT_TYPE' => 'application/json'], content: '{"id":8}');
        $id = $this->receptionId();
        RecordingHandler::$failing = false;

        $handling = self::getContainer()->get(ReceptionHandling::class);
        self::assertInstanceOf(ReceptionHandling::class, $handling);
        self::assertSame(ReceptionState::Handled, $handling->handle($id, replay: true)?->state);

        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->sleep(2 * 86400);
        $pruner = self::getContainer()->get(Pruner::class);
        self::assertInstanceOf(Pruner::class, $pruner);
        $pruner->prune();

        self::assertNull($this->store()->get($id)?->contentPath);
        self::assertSame(0, $this->contentRows());
    }

    #[Test]
    public function contentsKeptInFilesStayReadableWhateverTheSourceSaysNow(): void
    {
        $contents = self::getContainer()->get(ContentStoreInterface::class);
        self::assertInstanceOf(ContentStoreInterface::class, $contents);

        // Kept as files before the source switched to the database: the path says where.
        $contents->write('stored/2026/12/01/old', '{"id":1}');
        self::assertSame('{"id":1}', stream_get_contents($contents->readStream('stored/2026/12/01/old')));
        self::assertCount(1, new Finder()->files()->in(TestKernel::inboundDirectory()));

        $contents->write('database:stored/2026/12/01/new', '{"id":2}');
        self::assertSame('{"id":2}', stream_get_contents($contents->readStream('database:stored/2026/12/01/new')));
        $contents->delete('database:stored/2026/12/01/new');
        self::assertSame(0, $this->contentRows());
    }

    private function contentRows(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM tollbooth_inbound_content');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function receptionId(): string
    {
        $id = $this->json($this->client)['reception'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('tollbooth.test_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function store(): ReceptionStoreInterface
    {
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);

        return $store;
    }
}
