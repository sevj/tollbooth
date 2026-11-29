<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Contracts\Outcome\DeferredOutcome;
use Switchyard\Contracts\Outcome\OutcomeKind;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\RecordingOutcomes;
use Tollbooth\Tests\Fixtures\TestKernel;

final class InboundOutcomesTest extends FunctionalTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory(), TestKernel::partnerDirectory()]);
        RecordingOutcomes::$outcomes = [];
        $this->client = self::createClient(['environment' => 'inbound', 'debug' => false]);
        $this->client->disableReboot();
        $this->store()->setup();
    }

    #[Test]
    public function eachLineOfAnAckFileIsAnOutcomeOfTheFileWeDropped(): void
    {
        $this->drop('acks/ack-orders-20261129-0109.csv', "order;status\n48213;OK;\n48214;REJECTED;unknown sku\n");

        $this->polling()->poll('acks');

        $reception = $this->store()->find(new ReceptionQuery('acks'))[0];
        self::assertSame(ReceptionState::Handled, $reception->state);
        self::assertSame('2', $reception->metadata['outcomes']);
        self::assertSame(
            [['warehouse', 'orders-20261129-0109.csv', OutcomeKind::File, '48213', OutcomeStatus::Succeeded, false, null], ['warehouse', 'orders-20261129-0109.csv', OutcomeKind::File, '48214', OutcomeStatus::Failed, true, 'unknown sku']],
            array_map(static fn (DeferredOutcome $o): array => [$o->partner, $o->reference, $o->kind, $o->item, $o->status, $o->permanent, $o->reason], RecordingOutcomes::$outcomes),
        );
        self::assertSame('tollbooth:reception:'.$reception->id, (string) RecordingOutcomes::$outcomes[0]->evidence);

        $handling = self::getContainer()->get(ReceptionHandling::class);
        self::assertInstanceOf(ReceptionHandling::class, $handling);
        $handling->handle($reception->id, replay: true);
        self::assertCount(4, RecordingOutcomes::$outcomes);
        self::assertSame(RecordingOutcomes::$outcomes[0]->key(), RecordingOutcomes::$outcomes[2]->key(), 'A replay sends the same outcomes again, with the same keys.');

        $this->client->request('GET', '/switchyard/tollbooth/default/inbound/receptions/'.$reception->id, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Outcomes published', $html);
        self::assertStringContainsString('--cols: repeat(3, minmax(90px, 1fr))', $html, 'The ragged ack lines keep three columns, the header padded.');
    }

    #[Test]
    public function anUnreadableAckFileIsQuarantinedAndSendsNothing(): void
    {
        $this->drop('acks/ack-orders-1.csv', "order;status;reason\ngarbage\n");

        $this->polling()->poll('acks');

        self::assertSame(ReceptionState::Quarantined, $this->store()->find(new ReceptionQuery('acks'))[0]->state);
        self::assertSame([], RecordingOutcomes::$outcomes);
    }

    #[Test]
    public function aDeliveryWebhookIsOneOutcomeOfTheMessageItNames(): void
    {
        $this->client->request('POST', '/hooks/deliveries', content: '{"message_id":"<abc.123@mail.example>","event":"delivered"}');
        self::assertResponseStatusCodeSame(202);
        $this->client->request('POST', '/hooks/deliveries', content: '{"event":"opened"}');

        self::assertCount(1, RecordingOutcomes::$outcomes);
        $outcome = RecordingOutcomes::$outcomes[0];
        self::assertSame(['mailer', 'abc.123@mail.example', OutcomeKind::Message, OutcomeStatus::Succeeded], [$outcome->partner, $outcome->reference, $outcome->kind, $outcome->status]);
        $counts = array_map(static fn ($r): string => $r->metadata['outcomes'] ?? '-', $this->store()->find(new ReceptionQuery('deliveries')));
        sort($counts);
        self::assertSame(['0', '1'], $counts, 'The reception without a reference published none.');
    }

    private function drop(string $path, string $content): void
    {
        $file = TestKernel::partnerDirectory().'/'.$path;
        new Filesystem()->dumpFile($file, $content);
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        touch($file, $clock->now()->getTimestamp() - 120);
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
