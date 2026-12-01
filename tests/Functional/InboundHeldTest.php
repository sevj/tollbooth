<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Contracts\Signal\SignalEvent;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Inbound\Expectation\Expectations;
use Tollbooth\Inbound\Health\InboundSourceCheck;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\SourceRegistry;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\Inbound\RetryLater;
use Tollbooth\Tests\Fixtures\TestKernel;

/**
 * Per-source deduplication and held receptions (switchyard's docs/design/inbound-held.md).
 */
final class InboundHeldTest extends FunctionalTestCase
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

    protected function tearDown(): void
    {
        RecordingHandler::$retryLater = null;
        parent::tearDown();
    }

    #[Test]
    public function aSourceThatDoesNotDeduplicateHandlesTheSameContentEveryTime(): void
    {
        $this->post('notify', '{"id":7,"object_type_id":"0-1"}');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        $this->post('notify', '{"id":7,"object_type_id":"0-1"}');
        self::assertSame(202, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->json($this->client)['duplicate']);

        self::assertCount(2, RecordingHandler::$handled, 'the second change of the same contact is handled too');
    }

    #[Test]
    public function aDeduplicationWindowOnlyComparesWithRecentReceptions(): void
    {
        $this->post('recent', '{"siret":"123","id":"9"}');
        $this->post('recent', '{"siret":"123","id":"9"}');
        self::assertTrue($this->json($this->client)['duplicate'], 'the same content within 10 minutes is a duplicate');

        $this->clock()->sleep(11 * 60);
        $this->post('recent', '{"siret":"123","id":"9"}');
        self::assertFalse($this->json($this->client)['duplicate'], 'after the window, it is handled again');

        self::assertCount(2, RecordingHandler::$handled);
    }

    #[Test]
    public function aReceptionToldToTryAgainLaterIsHeldThenHandledByTheResumeTask(): void
    {
        $signals = $this->signals();
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');

        $this->post('notify', '{"id":7}');

        self::assertSame(202, $this->client->getResponse()->getStatusCode(), 'the sender gets its answer at once');
        $id = $this->receptionId();
        $held = $this->store()->get($id);
        self::assertSame(ReceptionState::Held, $held?->state);
        self::assertSame('run r1 is running on 7:123', $held->heldReason);
        self::assertSame($this->clock()->now()->modify('+30 seconds')->getTimestamp(), $held->heldUntil?->getTimestamp());
        self::assertSame($this->clock()->now()->getTimestamp(), $held->heldSince?->getTimestamp());
        self::assertNull($held->error, 'held is not failed');
        self::assertSame([], $signals->getArrayCopy(), 'nothing to alert about');
        self::assertSame(ReceptionState::Held, $this->store()->attempts($id)[0]->outcome ?? null);

        self::assertStringContainsString('0 held receptions', $this->resume(), 'not before its time');

        RecordingHandler::$retryLater = null;
        $this->clock()->sleep(31);
        self::assertStringContainsString('1 held reception handed', $this->resume());

        $handled = $this->store()->get($id);
        self::assertSame(ReceptionState::Handled, $handled?->state);
        self::assertNull($handled->heldUntil);
        self::assertCount(1, RecordingHandler::$handled);
    }

    #[Test]
    public function aReceptionHeldLongerThanItsSourceAllowsFails(): void
    {
        $signals = $this->signals();
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');
        $this->post('notify', '{"id":7}');
        $id = $this->receptionId();

        // Still held after 9 minutes: it keeps the time it started waiting.
        $this->clock()->sleep(9 * 60);
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');
        $this->resume();
        $stillHeld = $this->store()->get($id);
        self::assertSame(ReceptionState::Held, $stillHeld?->state);
        self::assertSame($this->clock()->now()->modify('-9 minutes')->getTimestamp(), $stillHeld->heldSince?->getTimestamp());

        $this->clock()->sleep(2 * 60);
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');
        $this->resume();

        $failed = $this->store()->get($id);
        self::assertSame(ReceptionState::Failed, $failed?->state);
        self::assertStringContainsString('beyond the max_hold of its source', (string) $failed->error);
        self::assertStringContainsString('run r1 is running on 7:123', (string) $failed->error);
        self::assertCount(1, $signals, 'a failed reception is a signal, as any other');
        self::assertSame([ReceptionState::Failed], array_map(static fn (object $reception): ReceptionState => $reception->state, $this->store()->find(new ReceptionQuery('notify'))));
    }

    #[Test]
    public function aHeldReceptionIsTakenByOneResumeOnlyAndIgnoresStaleMessages(): void
    {
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');
        $this->post('notify', '{"id":7}');
        $id = $this->receptionId();

        // A message left from an earlier dispatch does not handle it before its time.
        $handling = self::getContainer()->get(ReceptionHandling::class);
        self::assertInstanceOf(ReceptionHandling::class, $handling);
        $handling->handle($id);
        self::assertSame(ReceptionState::Held, $this->store()->get($id)?->state);
        self::assertCount(1, $this->store()->attempts($id), 'not even attempted');

        $this->clock()->sleep(31);
        self::assertSame([$id], $this->store()->heldDue($this->clock()->now()));
        self::assertSame([], $this->store()->heldDue($this->clock()->now()), 'a second resume finds it taken');
        self::assertSame(ReceptionState::Received, $this->store()->get($id)?->state);
        self::assertNotNull($this->store()->get($id)->heldSince, 'its wait goes on counting while it is handled again');
    }

    #[Test]
    public function aHeldReceptionIsNotPruned(): void
    {
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');
        $this->post('notify', '{"id":7}');
        $id = $this->receptionId();

        $future = $this->clock()->now()->modify('+1 year');
        self::assertSame([], $this->store()->expiredContents('notify', $future), 'its content is kept to handle it again');
        self::assertSame(0, $this->store()->deleteBefore('notify', $future));
        self::assertNotNull($this->store()->get($id)?->contentPath);
    }

    #[Test]
    public function aSourceCanDeduplicateOnItsEventIdOnlyOrWithinAWindow(): void
    {
        // carrier: event_id "id", the default rule (either), the whole retention.
        $this->post('carrier_by_id', '{"id":"evt_1","n":1}');
        $this->post('carrier_by_id', '{"id":"evt_1","n":2}');
        self::assertTrue($this->json($this->client)['duplicate'], 'same event id, other content');
        $this->post('carrier_by_id', '{"id":"evt_2","n":2}');
        self::assertFalse($this->json($this->client)['duplicate'], 'same content as nothing kept, other event id');

        $this->post('carrier_window', '{"id":"evt_3"}');
        $this->clock()->sleep(11 * 60);
        $this->post('carrier_window', '{"id":"evt_3"}');
        self::assertFalse($this->json($this->client)['duplicate'], 'either, within 10 minutes: an old event id no longer counts');
    }

    #[Test]
    public function receptionsHeldForMoreThanHalfTheirMaximumAreAFinding(): void
    {
        RecordingHandler::$retryLater = new RetryLater($this->clock()->now()->modify('+30 seconds'), 'run r1 is running on 7:123');
        $this->post('notify', '{"id":7}');

        self::assertSame(HealthStatus::Ok, $this->check()->status, 'held for a moment is fine');

        $this->clock()->sleep(6 * 60);
        $result = $this->check();
        self::assertSame(HealthStatus::Warning, $result->status);
        self::assertStringContainsString('1 reception held for 6 min', $result->summary);
    }

    private function post(string $source, string $body): void
    {
        $this->client->request('POST', '/hooks/'.str_replace('_', '-', $source), server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private function resume(): string
    {
        $kernel = $this->client->getKernel();
        $tester = new CommandTester(new Application($kernel)->find('tollbooth:inbound:resume'));
        self::assertSame(0, $tester->execute([]));

        return $tester->getDisplay();
    }

    private function check(): \Tollbooth\Core\Health\CheckResult
    {
        $container = self::getContainer();
        $sources = $container->get(SourceRegistry::class);
        $expectations = $container->get(Expectations::class);
        self::assertInstanceOf(SourceRegistry::class, $sources);
        self::assertInstanceOf(Expectations::class, $expectations);

        return new InboundSourceCheck('notify', $sources, $this->store(), $expectations, $this->clock())->check();
    }

    /**
     * @return \ArrayObject<int, SignalEvent>
     */
    private function signals(): \ArrayObject
    {
        /** @var \ArrayObject<int, SignalEvent> $signals */
        $signals = new \ArrayObject();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(SignalEvent::class, static function (SignalEvent $signal) use ($signals): void {
            $signals[] = $signal;
        });

        return $signals;
    }

    private function clock(): MockClock
    {
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock;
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
