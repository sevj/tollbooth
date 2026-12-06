<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Dashboard\Suite\TollboothReferenceResolver;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\CurrentCallCause;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;
use Tollbooth\Tests\Fixtures\Correlation\FakeWorkflows;
use Tollbooth\Tests\Fixtures\TestKernel;

final class CorrelationTest extends FunctionalTestCase
{
    private const int NOW = 1795615325;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        FakeWorkflows::$causes = [];
        FakeWorkflows::$origins = [];
        (new Filesystem())->remove(TestKernel::monitoringDatabase());
        (new Filesystem())->mkdir(\dirname(TestKernel::monitoringDatabase()));
        $this->client = self::createClient(['environment' => 'monitoring']);
        $this->storage()->setup();
    }

    public function testTheCallBeingServedIsTheCauseOfWhatItsHandlerStarts(): void
    {
        $this->client->request('GET', '/api/things/7');

        $call = $this->storage()->recent(new CallQuery())[0] ?? null;
        self::assertInstanceOf(CallRecord::class, $call);
        self::assertSame(['tollbooth:call:'.$call->id], FakeWorkflows::$causes);
        self::assertSame(['tollbooth:api:'.$call->group], FakeWorkflows::$origins, 'The call also names the API it is served by.');
        self::assertMatchesRegularExpression('/^[0-9a-f]{26}$/', $call->id);
        self::assertSame(\sprintf('%012x', self::NOW * 1000), substr($call->id, 0, 12));
    }

    public function testNothingIsTheCauseOutsideAnApiCall(): void
    {
        $this->client->request('GET', '/switchyard/tollbooth/apis/default/requests');
        self::assertResponseIsSuccessful();
        self::assertSame([null], FakeWorkflows::$causes);

        $cause = self::getContainer()->get(CurrentCallCause::class);
        self::assertInstanceOf(CurrentCauseProviderInterface::class, $cause);
        self::assertNull($cause->currentCause());
    }

    public function testAReferenceToACallLinksToItOnTheRequestsScreen(): void
    {
        $this->client->request('GET', '/api/things/7');
        $call = $this->storage()->recent(new CallQuery())[0] ?? null;
        self::assertInstanceOf(CallRecord::class, $call);

        $resolver = self::getContainer()->get(TollboothReferenceResolver::class);
        self::assertInstanceOf(TollboothReferenceResolver::class, $resolver);
        $resolved = $resolver->resolve(new ObjectReference('tollbooth', 'call', $call->id));
        self::assertNotNull($resolved);
        self::assertSame('/switchyard/tollbooth/apis/default/requests?call='.$call->id, $resolved->url);
        self::assertSame('Tollbooth · GET /api/things/7 · ip:127.0.0.1', $resolved->label);

        self::assertNull($resolver->resolve(new ObjectReference('tollbooth', 'call', '0000000000000000000000000a')));
        self::assertNull($resolver->resolve(new ObjectReference('tollbooth', 'key', $call->id)));
        self::assertNull($resolver->resolve(new ObjectReference('fluxx', 'run', $call->id)));
    }

    public function testTheCallDetailOpensOutsideTheFiltersAndShowsWhatTheCallStarted(): void
    {
        $this->client->request('GET', '/api/things/7');
        $call = $this->storage()->recent(new CallQuery())[0] ?? null;
        self::assertInstanceOf(CallRecord::class, $call);

        $this->client->request('GET', '/switchyard/tollbooth/apis/default/requests', ['q' => 'status:5xx', 'call' => $call->id], server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('No call matches these filters.', $html);
        self::assertStringContainsString('<span>'.$call->id.'</span>', $html);
        self::assertStringContainsString('<span>Started</span>', $html);
        self::assertStringContainsString('<a href="/fluxx/runs/run1">run1 · order_sync</a>', $html, 'with its product\'s mark, its name not repeated');
        self::assertStringContainsString('screening s1', $html);
        self::assertSame(1, substr_count($html, 'run1 · order_sync'));

        $this->client->request('GET', '/switchyard/tollbooth/apis/default/requests', ['call' => $call->id], server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertStringContainsString('<span>Lancé</span>', (string) $this->client->getResponse()->getContent());
    }

    public function testACallThatStartedNothingHasNoStartedSection(): void
    {
        $id = $this->record(self::NOW * 1000, self::NOW * 1000, 'quiet');

        $this->client->request('GET', '/switchyard/tollbooth/apis/default/requests', ['call' => $id]);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<span>'.$id.'</span>', $html);
        self::assertStringNotContainsString('data-started', $html);
    }

    public function testTheLiveTailCatchesASlowCallThatStartedBeforeTheLastOneShown(): void
    {
        $slow = $this->record((self::NOW - 10) * 1000, self::NOW * 1000, 'slow');
        $quick = $this->record((self::NOW - 5) * 1000, (self::NOW - 4) * 1000, 'quick');

        $feed = $this->feed($quick);
        self::assertSame($slow, $feed['last']);
        self::assertIsString($feed['html']);
        self::assertSame(1, substr_count($feed['html'], 'class="sy-tr'));

        self::assertSame('', $this->feed($slow)['html']);
    }

    /**
     * @return array<mixed>
     */
    private function feed(string $after): array
    {
        $this->client->request('GET', '/switchyard/tollbooth/apis/default/requests/feed', ['after' => $after]);
        $feed = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($feed);

        return $feed;
    }

    private function record(int $startedAt, int $occurredAt, string $name): string
    {
        $id = \sprintf('%012x', $startedAt).substr(md5($name), 0, 14);
        $this->storage()->record(new CallRecord(
            id: $id,
            occurredAt: $occurredAt,
            endpoint: 'tollbooth_get_thing',
            group: 'default',
            method: 'GET',
            path: '/api/things/1',
            status: 200,
            duration: 5.0,
            consumerId: 'ip:127.0.0.1',
            consumerName: 'ip:127.0.0.1',
            authMethod: 'anonymous',
        ));

        return $id;
    }

    private function storage(): DoctrineCallStorage
    {
        $storage = self::getContainer()->get(DoctrineCallStorage::class);
        self::assertInstanceOf(DoctrineCallStorage::class, $storage);

        return $storage;
    }
}
