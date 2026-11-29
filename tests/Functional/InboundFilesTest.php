<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

final class InboundFilesTest extends FunctionalTestCase
{
    private KernelInterface $app;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory(), TestKernel::partnerDirectory()]);
        RecordingHandler::$handled = [];
        RecordingHandler::$failing = false;
        $this->app = self::bootKernel(['environment' => 'inbound', 'debug' => false]);
        $this->store()->setup();
    }

    #[Test]
    public function stableMatchingFilesAreKeptHandledAndMovedToTheArchive(): void
    {
        $this->drop('out/orders_1.csv', "id;qty\n1;3\n", 120);
        $this->drop('out/orders_2.csv', "id;qty\n2;1\n", 10);
        $this->drop('out/readme.txt', 'not an order', 120);

        $result = $this->polling()->poll('warehouse');

        self::assertSame([2, 1, 0, 1], [$result->found, $result->received, $result->duplicates, $result->unstable]);
        self::assertSame(["id;qty\n1;3\n"], array_column(RecordingHandler::$handled, 'content'));
        self::assertFileExists(TestKernel::partnerDirectory().'/archive/orders_1.csv');
        self::assertFileDoesNotExist(TestKernel::partnerDirectory().'/out/orders_1.csv');
        self::assertFileExists(TestKernel::partnerDirectory().'/out/orders_2.csv');

        $reception = $this->store()->find(new ReceptionQuery('warehouse'))[0];
        self::assertSame(ReceptionState::Handled, $reception->state);
        self::assertSame('out/orders_1.csv', $reception->metadata['path']);
        self::assertSame('text/csv', $reception->contentType);

        $state = $this->store()->pollState('warehouse');
        self::assertSame([2, 1, null], [$state?->found, $state?->received, $state?->error]);
    }

    #[Test]
    public function theSameFileSentAgainIsADuplicate(): void
    {
        $this->drop('out/orders_1.csv', "id;qty\n1;3\n", 120);
        $this->polling()->poll('warehouse');
        $this->drop('out/orders_1_again.csv', "id;qty\n1;3\n", 120);

        $result = $this->polling()->poll('warehouse');

        self::assertSame([1, 0, 1], [$result->found, $result->received, $result->duplicates]);
        self::assertCount(1, RecordingHandler::$handled);
        self::assertFileExists(TestKernel::partnerDirectory().'/archive/orders_1_again.csv');
    }

    #[Test]
    public function filesLeftInPlaceAreReadOnceUntilTheyChange(): void
    {
        $this->drop('catalog/prices.json', '{"a":1}', 600);
        $this->polling()->poll('catalog');
        $second = $this->polling()->poll('catalog');

        self::assertSame([1, 0], [$second->found, $second->received]);
        self::assertCount(1, RecordingHandler::$handled);

        $this->drop('catalog/prices.json', '{"a":2}', 400);
        $third = $this->polling()->poll('catalog');
        self::assertSame(1, $third->received);
        self::assertSame(['{"a":1}', '{"a":2}'], array_column(RecordingHandler::$handled, 'content'));
        self::assertFileExists(TestKernel::partnerDirectory().'/catalog/prices.json');
    }

    #[Test]
    public function aPollFailureIsRecordedAndTheCommandFails(): void
    {
        $this->drop('out/orders_1.csv', 'x', 120);
        new Filesystem()->mkdir(TestKernel::partnerDirectory().'/archive/orders_1.csv/blocked');

        $tester = new CommandTester(new Application($this->app)->find('tollbooth:inbound:poll'));

        self::assertSame(1, $tester->execute(['source' => 'warehouse']));
        self::assertStringContainsString('failed', $tester->getDisplay());
        self::assertNotNull($this->store()->pollState('warehouse')?->error);
    }

    #[Test]
    public function aWebhookSourceCannotBePolled(): void
    {
        $tester = new CommandTester(new Application($this->app)->find('tollbooth:inbound:poll'));

        self::assertSame(1, $tester->execute(['source' => 'carrier']));
        self::assertStringContainsString('not polled', $tester->getDisplay());
    }

    private function drop(string $path, string $content, int $ageSeconds): void
    {
        $file = TestKernel::partnerDirectory().'/'.$path;
        new Filesystem()->dumpFile($file, $content);
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        touch($file, $clock->now()->getTimestamp() - $ageSeconds);
        clearstatcache();
    }

    private function polling(): Polling
    {
        $polling = self::getContainer()->get(Polling::class);
        self::assertInstanceOf(Polling::class, $polling);

        return $polling;
    }

    private function store(): ReceptionStoreInterface
    {
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);

        return $store;
    }
}
