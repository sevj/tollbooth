<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Contracts\Inbound\FeedItem;
use Switchyard\Contracts\Inbound\FeedSource;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Inbound\Feed\ReceptionFeed;
use Tollbooth\Inbound\Health\InboundSourceCheck;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

/**
 * A source marked "pull: true": its receptions wait for a workflow step to read them in batches.
 */
final class InboundPullTest extends FunctionalTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory()]);
        RecordingHandler::$handled = [];
        $this->client = self::createClient(['environment' => 'inbound', 'debug' => false]);
        $this->client->disableReboot();
        $this->store()->setup();
    }

    #[Test]
    public function aPullSourceKeepsItsReceptionsForTheNextRun(): void
    {
        foreach (['e1', 'e2', 'e3'] as $event) {
            $this->event($event);
            self::assertSame(202, $this->client->getResponse()->getStatusCode());
        }

        self::assertSame([], RecordingHandler::$handled, 'Nothing is handled at reception.');
        $events = array_values(array_filter($this->feed()->sources(), static fn (FeedSource $source): bool => 'events' === $source->name));
        self::assertCount(1, $events);
        self::assertSame(['bank', 'webhook', 3], [$events[0]->partner, $events[0]->channel, $events[0]->waiting]);
        self::assertNotContains('carrier', array_map(static fn (FeedSource $source): string => $source->name, $this->feed()->sources()), 'Only the pull sources are offered.');
    }

    #[Test]
    public function aRunClaimsReadsFailsAndFinishesItsReceptions(): void
    {
        foreach (['e1', 'e2', 'e3'] as $event) {
            $this->event($event);
        }
        $run = new ObjectReference('fluxx', 'run', '42');
        $items = $this->feed()->claim('events', $run, 2, $this->now()->modify('+10 minutes'));

        self::assertSame(['e1', 'e2'], array_map(static fn (FeedItem $item): ?string => $item->externalId, $items), 'Oldest first.');
        self::assertSame('tollbooth:reception:'.$items[0]->id, (string) $items[0]->reference);
        self::assertSame(1, $this->feed()->sources()[0]->waiting);
        self::assertSame(2, $this->feed()->renew($run, $this->now()->modify('+20 minutes')));

        $stream = $this->feed()->open($run, $items[0]->id);
        self::assertSame('{"id":"e1"}', stream_get_contents($stream));
        fclose($stream);
        try {
            $this->feed()->open(new ObjectReference('fluxx', 'run', '43'), $items[0]->id);
            self::fail('Another run cannot read it.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('does not hold', $exception->getMessage());
        }

        $this->feed()->fail($run, $items[0]->id, 'line 3: unknown account');
        $this->feed()->finish($run, true);

        $first = $this->store()->get($items[0]->id);
        $second = $this->store()->get($items[1]->id);
        self::assertSame([ReceptionState::Failed, 'line 3: unknown account'], [$first?->state, $first?->error]);
        self::assertSame([ReceptionState::Handled, 'fluxx:run:42', null], [$second?->state, $second?->started, $second?->claimedBy]);
        self::assertSame('fluxx:run:42', $this->store()->attempts($items[1]->id)[0]->operator);

        // A replay puts the failed one back in the queue of the next run.
        $handling = self::getContainer()->get(ReceptionHandling::class);
        self::assertInstanceOf(ReceptionHandling::class, $handling);
        self::assertSame(ReceptionState::Received, $handling->handle($items[0]->id, replay: true)?->state);
        self::assertSame(2, $this->feed()->sources()[0]->waiting);
    }

    #[Test]
    public function aCancelledRunOrAnEndedLeaseGivesTheReceptionsBack(): void
    {
        $this->event('e1');
        $cancelled = new ObjectReference('fluxx', 'run', '1');
        self::assertCount(1, $this->feed()->claim('events', $cancelled, 10, $this->now()->modify('+10 minutes')));
        self::assertSame([], $this->feed()->claim('events', new ObjectReference('fluxx', 'run', '2'), 10, $this->now()->modify('+10 minutes')), 'Taken already.');
        $this->feed()->release($cancelled);

        $crashed = new ObjectReference('fluxx', 'run', '3');
        self::assertCount(1, $this->feed()->claim('events', $crashed, 10, $this->now()->modify('+1 minute')));
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+2 minutes');

        $next = $this->feed()->claim('events', new ObjectReference('fluxx', 'run', '4'), 10, $this->now()->modify('+10 minutes'));
        self::assertCount(1, $next, 'The lease of the crashed run ended.');
        $this->feed()->finish($crashed, false, 'too late');
        self::assertSame(ReceptionState::Claimed, $this->store()->get($next[0]->id)?->state, 'The crashed run no longer holds it.');
    }

    #[Test]
    public function aClaimNeedsAPullSourceAndAtLeastOneReception(): void
    {
        foreach ([['carrier', 1, 'not an inbound source marked "pull: true"'], ['events', 0, 'at least 1']] as [$source, $limit, $message]) {
            try {
                $this->feed()->claim($source, new ObjectReference('fluxx', 'run', '1'), $limit, $this->now());
                self::fail($message);
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function receptionsWaitingTooLongAreAWarning(): void
    {
        $this->event('e1');
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+2 hours');

        $check = self::getContainer()->get('tollbooth.inbound.check.events');
        self::assertInstanceOf(InboundSourceCheck::class, $check);
        $keys = array_column($check->findings(), 'key');
        self::assertContains('waiting', $keys);
    }

    private function event(string $id): void
    {
        $this->client->request('POST', '/hooks/events', server: ['CONTENT_TYPE' => 'application/json'], content: '{"id":"'.$id.'"}');
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+1 second');
    }

    private function feed(): ReceptionFeed
    {
        $feed = self::getContainer()->get(ReceptionFeed::class);
        self::assertInstanceOf(ReceptionFeed::class, $feed);

        return $feed;
    }

    private function store(): ReceptionStoreInterface
    {
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);

        return $store;
    }

    private function now(): \DateTimeImmutable
    {
        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);

        return $clock->now();
    }
}
