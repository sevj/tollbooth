<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Contracts\Signal\SignalEvent;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Inbound\Channel;
use Tollbooth\Inbound\Pruner;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\Receptions;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\SourceRegistry;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;
use Tollbooth\Tests\Fixtures\Inbound\FakeWorkflowTargets;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\Inbound\RefundEventsHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

final class InboundWebhookTest extends FunctionalTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory()]);
        RecordingHandler::$handled = [];
        RecordingHandler::$failing = false;
        $this->client = self::createClient(['environment' => 'inbound', 'debug' => false]);
        $this->store()->setup();
        $calls = self::getContainer()->get(DoctrineCallStorage::class);
        self::assertInstanceOf(DoctrineCallStorage::class, $calls);
        $calls->setup();
    }

    #[Test]
    public function aSignedWebhookIsKeptAndHandled(): void
    {
        $this->carrier('{"id":"evt_1","status":"delivered"}');

        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        $id = $this->receptionId();
        self::assertSame([['id' => $id, 'source' => 'carrier', 'content' => '{"id":"evt_1","status":"delivered"}']], RecordingHandler::$handled);

        $reception = $this->store()->get($id);
        self::assertNotNull($reception);
        self::assertSame(ReceptionState::Handled, $reception->state);
        self::assertSame('evt_1', $reception->externalId);
        self::assertSame(1, $reception->attempts);
        self::assertSame('[redacted]', $reception->metadata['header.x-signature']);
        self::assertSame('hmac ok', $reception->verification);
    }

    #[Test]
    public function aWebhookDeliveredTwiceIsHandledOnce(): void
    {
        $this->carrier('{"id":"evt_2"}');
        $first = $this->receptionId();
        $this->carrier('{"id":"evt_2","retry":true}');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->json($this->client)['duplicate']);
        self::assertCount(1, RecordingHandler::$handled);
        $duplicates = $this->store()->find(new ReceptionQuery('carrier', [ReceptionState::Duplicate]));
        self::assertCount(1, $duplicates);
        self::assertSame($first, $duplicates[0]->duplicateOf);
        self::assertNull($duplicates[0]->contentPath);
    }

    #[Test]
    public function aBadSignatureIsRejectedAndNeverHandled(): void
    {
        $this->client->request('POST', '/hooks/carrier', server: ['HTTP_X_SIGNATURE' => 'sha256=forged', 'CONTENT_TYPE' => 'application/json'], content: '{"id":"evt_3"}');
        $forged = $this->client->getResponse()->getStatusCode();
        $this->client->request('POST', '/hooks/carrier', server: ['CONTENT_TYPE' => 'application/json'], content: '{"id":"evt_3"}');
        $unsigned = $this->client->getResponse()->getStatusCode();

        self::assertSame([401, 401], [$forged, $unsigned]);

        self::assertSame([], RecordingHandler::$handled);
        $rejected = $this->store()->find(new ReceptionQuery('carrier', [ReceptionState::Rejected]));
        $reasons = array_map(static fn ($reception): ?string => $reception->verification, $rejected);
        sort($reasons);
        self::assertSame(['signature mismatch', 'signature missing'], $reasons);
        self::assertNull($rejected[0]->contentPath);
    }

    #[Test]
    public function aTimestampedSignatureIsCheckedWithItsTolerance(): void
    {
        $now = new \DateTimeImmutable(TestKernel::NOW)->getTimestamp();
        $body = '{"amount":12}';

        $this->payments($body, $now, 'pay_1');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        self::assertSame('pay_1', $this->store()->get($this->receptionId())?->externalId);

        $this->payments($body, $now - 3600, 'pay_2');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        $this->payments(str_repeat('x', 65), $now, 'pay_3');
        self::assertSame(413, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, RecordingHandler::$handled);
    }

    #[Test]
    public function aFailedReceptionIsReplayedFromItsOriginal(): void
    {
        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_4"}');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        $id = $this->receptionId();
        $failed = $this->store()->get($id);
        self::assertSame(ReceptionState::Failed, $failed?->state);
        self::assertStringContainsString('The warehouse is down.', (string) $failed->error);

        RecordingHandler::$failing = false;
        $handling = self::getContainer()->get(ReceptionHandling::class);
        self::assertInstanceOf(ReceptionHandling::class, $handling);
        $replayed = $handling->handle($id, replay: true, operator: 'ops@example.test');

        self::assertSame(ReceptionState::Handled, $replayed?->state);
        self::assertSame(2, $replayed->attempts);
        self::assertSame('{"id":"evt_4"}', RecordingHandler::$handled[0]['content']);
        $attempts = $this->store()->attempts($id);
        self::assertSame([ReceptionState::Failed, ReceptionState::Handled], array_map(static fn ($attempt): ReceptionState => $attempt->outcome, $attempts));
        self::assertSame('ops@example.test', $attempts[1]->operator);
        self::assertTrue($attempts[1]->replay);
    }

    #[Test]
    public function aSourceCanStartAFluxxWorkflowWithTheReceptionAsItsCause(): void
    {
        FakeWorkflowTargets::$started = [];
        $this->client->request('POST', '/hooks/orders', server: ['CONTENT_TYPE' => 'application/json'], content: '{"order":42}');

        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        $id = $this->receptionId();
        self::assertSame([[
            'target' => 'fluxx.workflow.orders_import',
            'parameters' => ['reception' => $id, 'source' => 'orders'],
            'cause' => 'tollbooth:reception:'.$id,
        ]], FakeWorkflowTargets::$started);

        $receptions = self::getContainer()->get(Receptions::class);
        self::assertInstanceOf(Receptions::class, $receptions);
        $reception = $receptions->get($id);
        self::assertNotNull($reception);
        self::assertSame(ReceptionState::Handled, $reception->state);
        self::assertSame('fluxx:run:run-1', $reception->started);
        self::assertSame('{"order":42}', $receptions->content($reception)->contents());
    }

    #[Test]
    public function aWorkflowNoProductOffersFailsTheReception(): void
    {
        $this->client->request('POST', '/hooks/nowhere', content: '{}');

        $reception = $this->store()->get($this->receptionId());
        self::assertSame(ReceptionState::Failed, $reception?->state);
        self::assertStringContainsString('No installed product offers the workflow "not_installed"', (string) $reception->error);
    }

    #[Test]
    public function aFailedReceptionIsASignalForFlagman(): void
    {
        $signals = [];
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(\Symfony\Component\EventDispatcher\EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(SignalEvent::class, static function (SignalEvent $signal) use (&$signals): void {
            $signals[] = $signal;
        });

        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_s1"}');
        RecordingHandler::$failing = false;
        $this->carrier('{"id":"evt_s2"}');

        self::assertCount(1, $signals);
        self::assertSame('tollbooth.inbound.failed', $signals[0]->type);
        self::assertSame('tollbooth:source:carrier', (string) $signals[0]->subject);
        self::assertSame(['source' => 'carrier', 'partner' => 'carrier', 'channel' => 'webhook', 'reception' => $this->receptionIdOf('evt_s1')], $signals[0]->attributes);
        self::assertStringContainsString('The warehouse is down.', $signals[0]->message);
    }

    #[Test]
    public function anUnreadableReceptionIsQuarantined(): void
    {
        $this->carrier('{"id":"evt_5","note":"unreadable"}');

        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        self::assertSame(ReceptionState::Quarantined, $this->store()->get($this->receptionId())?->state);
    }

    #[Test]
    public function contentsArePrunedAfterTheirSourceRetention(): void
    {
        $now = new \DateTimeImmutable(TestKernel::NOW)->getTimestamp();
        $this->payments('{"amount":3}', $now, 'pay_9');
        $payment = $this->receptionId();
        $this->carrier('{"id":"evt_9"}');
        $carrier = $this->receptionId();

        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+2 days');
        $pruner = self::getContainer()->get(Pruner::class);
        self::assertInstanceOf(Pruner::class, $pruner);

        self::assertSame(['contents' => 1, 'receptions' => 0], $pruner->prune());
        self::assertNull($this->store()->get($payment)?->contentPath);
        self::assertNotNull($this->store()->get($carrier)?->contentPath);
    }

    #[Test]
    public function aWebhookDeclaredOnItsHandlerIsASourceLikeTheConfiguredOnes(): void
    {
        RefundEventsHandler::$handled = [];
        $sources = self::getContainer()->get(SourceRegistry::class);
        self::assertInstanceOf(SourceRegistry::class, $sources);
        $source = $sources->get('refund_events');
        self::assertSame(Channel::Webhook, $source->channel);
        self::assertSame('bank', $source->partner);
        self::assertSame('/hooks/refunds', $source->path);
        self::assertSame(7200, $source->expectEvery);

        $body = '{"id":"rf_1","amount":12}';
        $sign = static fn (string $secret): array => ['HTTP_X_REFUND_SIGNATURE' => hash_hmac('sha256', $body, $secret), 'CONTENT_TYPE' => 'application/json'];
        $this->client->request('POST', '/hooks/refunds', server: $sign('wrong'), content: $body);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame([], RefundEventsHandler::$handled);

        $this->client->request('POST', '/hooks/refunds', server: $sign('refund-secret'), content: $body);
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/hooks/refunds', server: $sign('refund-secret'), content: $body);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The event id deduplicates it.');

        self::assertSame([['source' => 'refund_events', 'content' => $body]], RefundEventsHandler::$handled);
        $handled = $this->store()->find(new ReceptionQuery('refund_events', [ReceptionState::Handled]));
        self::assertCount(1, $handled);
        self::assertSame('rf_1', $handled[0]->externalId);
        self::assertSame('hmac ok', $handled[0]->verification);
    }

    #[Test]
    public function everyWebhookCallIsCountedApartFromTheApiCalls(): void
    {
        $this->carrier('{"id":"evt_m1"}');
        $this->carrier('{"id":"evt_m1"}');
        $this->client->request('POST', '/hooks/carrier', server: ['HTTP_X_SIGNATURE' => 'sha256=forged', 'CONTENT_TYPE' => 'application/json'], content: '{"id":"evt_m2"}');
        $this->client->request('POST', '/hooks/payments', server: ['CONTENT_TYPE' => 'application/json'], content: str_repeat('x', 100));

        $calls = self::getContainer()->get(DoctrineCallStorage::class);
        self::assertInstanceOf(DoctrineCallStorage::class, $calls);
        $carrier = $calls->recent(new CallQuery(endpoint: 'carrier', group: CallRecord::WEBHOOKS));
        $byStatus = [];
        foreach ($carrier as $call) {
            $byStatus[$call->status] = $call;
        }
        ksort($byStatus);
        self::assertSame([200, 202, 401], array_keys($byStatus), 'Accepted, duplicate and refused calls are all counted.');
        $refused = $byStatus[401];
        self::assertSame(['partner:carrier', 'carrier', 'hmac', '/hooks/carrier', 'POST'], [$refused->consumerId, $refused->consumerName, $refused->authMethod, $refused->path, $refused->method]);
        self::assertSame('signature mismatch', $refused->error);
        self::assertNull($byStatus[202]->error);

        $payments = $calls->recent(new CallQuery(endpoint: 'payments', group: CallRecord::WEBHOOKS));
        self::assertSame([[413, 'body too large', 'partner:bank']], array_map(static fn (CallRecord $call): array => [$call->status, $call->error, $call->consumerId], $payments));

        self::assertSame([], $calls->recent(new CallQuery()), 'A query naming no group reads the API calls only.');
        self::assertSame([], $calls->totals(0, 4102444800, 'consumer'));
        self::assertSame(4, array_sum(array_map(static fn ($stats): int => $stats->calls, $calls->totals(0, 4102444800, 'endpoint', new CallQuery(group: CallRecord::WEBHOOKS)))));
    }

    private function carrier(string $body): void
    {
        $this->client->request('POST', '/hooks/carrier', server: [
            'HTTP_X_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, 'carrier-secret'),
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);
    }

    private function payments(string $body, int $timestamp, string $event): void
    {
        $this->client->request('POST', '/hooks/payments', server: [
            'HTTP_PAY_SIGNATURE' => \sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp.'.'.$body, 'pay-secret')),
            'HTTP_X_EVENT_ID' => $event,
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);
    }

    private function receptionIdOf(string $externalId): string
    {
        foreach ($this->store()->find(new ReceptionQuery('carrier')) as $reception) {
            if ($externalId === $reception->externalId) {
                return $reception->id;
            }
        }
        self::fail('No reception '.$externalId);
    }

    private function receptionId(): string
    {
        $id = $this->json($this->client)['reception'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function store(): ReceptionStoreInterface
    {
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);

        return $store;
    }
}
