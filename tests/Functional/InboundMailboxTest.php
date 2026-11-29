<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\FakeImapServer;
use Tollbooth\Tests\Fixtures\Inbound\Mails;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

final class InboundMailboxTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory()]);
        RecordingHandler::$handled = [];
        RecordingHandler::$failing = false;
        FakeImapServer::reset();
        self::bootKernel(['environment' => 'inbound', 'debug' => false]);
        $this->store()->setup();
    }

    #[Test]
    public function matchingAttachmentsOfAcceptedMailsBecomeReceptions(): void
    {
        $priceList = FakeImapServer::deliver(Mails::priceList());
        FakeImapServer::deliver(Mails::priceList('spam@elsewhere.example', 'Spammer <offers@elsewhere.example>'));
        FakeImapServer::deliver(Mails::plain('Hello', 'hello@supplier.example'));

        $result = $this->polling()->poll('prices');

        self::assertSame([1, 1, 0], [$result->found, $result->received, $result->duplicates]);
        self::assertSame(["sku;price\nA1;9.90\n"], array_column(RecordingHandler::$handled, 'content'));
        $reception = $this->store()->find(new ReceptionQuery('prices'))[0];
        self::assertSame('pl-2026-11@supplier.example#prices.csv', $reception->externalId);
        self::assertSame('sales@supplier.example', $reception->metadata['from']);
        self::assertSame('Price list de décembre', $reception->metadata['subject']);
        self::assertSame('prices.csv', $reception->metadata['name']);
        self::assertSame('text/csv', $reception->contentType);

        self::assertArrayHasKey($priceList, FakeImapServer::$folders['Processed']);
        self::assertCount(2, FakeImapServer::$folders['INBOX']);
        self::assertContains('CREATE "Processed"', FakeImapServer::$log);
    }

    #[Test]
    public function theSamePriceListSentTwiceIsADuplicate(): void
    {
        FakeImapServer::deliver(Mails::priceList());
        $this->polling()->poll('prices');
        FakeImapServer::deliver(Mails::priceList('resent@supplier.example'));

        $result = $this->polling()->poll('prices');

        self::assertSame([0, 1], [$result->received, $result->duplicates]);
        self::assertCount(1, RecordingHandler::$handled);
    }

    #[Test]
    public function wholeMailsAreKeptAndFlaggedSeen(): void
    {
        FakeImapServer::deliver(Mails::plain('Where is my parcel?', 'q1@example.test'), 'Support');
        FakeImapServer::deliver(Mails::plain('Refund', 'q2@example.test'), 'Support');

        $first = $this->polling()->poll('support');
        $second = $this->polling()->poll('support');

        self::assertSame([2, 0], [$first->received, $second->found]);
        self::assertSame([true, true], array_column(FakeImapServer::$folders['Support'], 'seen'));
        self::assertStringContainsString('Subject: Refund', RecordingHandler::$handled[1]['content']);
        self::assertSame('message/rfc822', $this->store()->find(new ReceptionQuery('support'))[0]->contentType);
    }

    #[Test]
    public function serversWithoutMoveGetACopyThenADelete(): void
    {
        FakeImapServer::$move = false;
        $uid = FakeImapServer::deliver(Mails::priceList());

        $this->polling()->poll('prices');

        self::assertArrayHasKey($uid, FakeImapServer::$folders['Processed']);
        self::assertArrayNotHasKey($uid, FakeImapServer::$folders['INBOX']);
        self::assertContains('UID EXPUNGE '.$uid, FakeImapServer::$log);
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
