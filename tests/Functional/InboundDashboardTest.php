<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolFailure;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Ui\Form\FormGuard;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\SourceRegistry;
use Tollbooth\Mcp\ListEndpointsTool;
use Tollbooth\Mcp\ListReceptionsTool;
use Tollbooth\Mcp\ListRequestsTool;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;
use Tollbooth\Tests\Fixtures\Inbound\RecordingHandler;
use Tollbooth\Tests\Fixtures\TestKernel;

final class InboundDashboardTest extends FunctionalTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        new Filesystem()->remove([TestKernel::inboundDatabase(), TestKernel::inboundDirectory(), TestKernel::partnerDirectory()]);
        RecordingHandler::$handled = [];
        RecordingHandler::$failing = false;
        $this->client = self::createClient(['environment' => 'inbound', 'debug' => false]);
        $this->store()->setup();
        $calls = self::getContainer()->get(DoctrineCallStorage::class);
        self::assertInstanceOf(DoctrineCallStorage::class, $calls);
        $calls->setup();
    }

    #[Test]
    public function theSourcesScreenListsEverySourceWorstFirstInBothLanguages(): void
    {
        $this->carrier('{"id":"evt_d1"}');

        $this->client->request('GET', '/switchyard/tollbooth/inbound', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['carrier', 'payments', 'warehouse', 'catalog', 'prices', 'support', 'orders'] as $source) {
            self::assertStringContainsString('/switchyard/tollbooth/inbound/sources/'.$source, $html);
        }
        self::assertStringContainsString('Last received 0 s ago; one is expected every 6 h.', $html);
        self::assertStringContainsString('Never polled', $html);
        self::assertLessThan(strpos($html, 'inbound/sources/carrier'), strpos($html, 'inbound/sources/warehouse'));

        $this->client->request('GET', '/switchyard/tollbooth/inbound', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertStringContainsString('Dernier envoi il y a 0 s', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Entrant', (string) $this->client->getResponse()->getContent());
    }

    #[Test]
    public function theInboundPagesFollowTheReceptionsLive(): void
    {
        $this->carrier('{"id":"evt_live"}');

        foreach (['/switchyard/tollbooth/inbound' => ['figures', 'sources'], '/switchyard/tollbooth/inbound/sources/carrier' => ['source-health', 'pipeline', 'calls', 'recent'], '/switchyard/tollbooth/inbound/sources/warehouse' => ['source-health', 'recent'], '/switchyard/tollbooth/inbound/receptions?source=carrier' => ['receptions-count', 'receptions']] as $page => $regions) {
            $this->client->request('GET', $page, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
            self::assertResponseIsSuccessful($page);
            $html = (string) $this->client->getResponse()->getContent();
            self::assertMatchesRegularExpression('/data-refresh(?!-region)/', $html, $page.': the live indicator');
            foreach ($regions as $region) {
                self::assertStringContainsString('data-refresh-region="'.$region.'"', $html, $page);
            }
        }
    }

    #[Test]
    public function theHomePageCountsTheReceptionsOfTheDayApartFromTheApiCalls(): void
    {
        $this->carrier('{"id":"evt_h1"}');
        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_h2"}');
        RecordingHandler::$failing = false;
        $failed = $this->store()->find(new ReceptionQuery('carrier', [ReceptionState::Failed]))[0]->id;

        $this->client->request('GET', '/switchyard/tollbooth', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<h1 class="bad">6 failures.</h1>', $html, 'the sources never polled or late, and the one to replay');
        self::assertStringContainsString('No API call today, 2 receptions.', $html, 'the webhooks\' calls are counted as receptions, never as API calls');
        self::assertMatchesRegularExpression('#aria-label="2 [^"]*since midnight, 1 failed\."#', $html);
        self::assertStringContainsString('<a class="sy-feed-row" href="/switchyard/tollbooth/inbound/receptions/'.$failed.'"><span class="sy-dot bad" aria-hidden="true"></span><span><b>carrier</b><span class="what">failed · webhook</span>', $html);
        self::assertStringContainsString('<a class="sy-feed-more" href="/switchyard/tollbooth/inbound/receptions">All receptions →</a>', $html);
    }

    #[Test]
    public function aFailedReceptionCanBeReadThenReplayedFromItsPage(): void
    {
        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_d2","sku":"A1"}');
        $id = $this->store()->find(new ReceptionQuery('carrier'))[0]->id;
        RecordingHandler::$failing = false;

        foreach (['/switchyard/tollbooth/inbound/sources/carrier', '/switchyard/tollbooth/inbound/receptions?state=replay', '/switchyard/tollbooth/inbound/receptions?source=carrier'] as $page) {
            $this->client->request('GET', $page, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
            self::assertResponseIsSuccessful($page);
            self::assertStringContainsString('/inbound/receptions/'.$id, (string) $this->client->getResponse()->getContent(), $page);
        }

        $this->client->request('GET', '/switchyard/tollbooth/inbound/receptions/'.$id, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('The warehouse is down.', $html);
        self::assertStringContainsString('&quot;sku&quot;: &quot;A1&quot;', $html);
        self::assertStringContainsString('data-confirm="Handle this reception again?"', $html);
        self::assertStringContainsString('[redacted]', $html);

        $this->client->request('GET', '/switchyard/tollbooth/inbound/receptions/'.$id.'/content');
        self::assertResponseIsSuccessful();
        self::assertSame('{"id":"evt_d2","sku":"A1"}', $this->client->getInternalResponse()->getContent());

        $this->client->request('POST', '/switchyard/tollbooth/inbound/receptions/'.$id.'/replay', ['_token' => new FormGuard('test')->token('inbound_replay', $id)]);
        self::assertResponseRedirects('/switchyard/tollbooth/inbound/receptions/'.$id.'?replayed=handled', 303);
        self::assertSame(ReceptionState::Handled, $this->store()->get($id)?->state);

        $this->client->request('POST', '/switchyard/tollbooth/inbound/receptions/'.$id.'/replay', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function aFilesSourceCanBePolledFromItsPage(): void
    {
        $file = TestKernel::partnerDirectory().'/out/orders_7.csv';
        new Filesystem()->dumpFile($file, "id;qty\n7;1\n");
        touch($file, new \DateTimeImmutable(TestKernel::NOW)->getTimestamp() - 300);

        $this->client->request('POST', '/switchyard/tollbooth/inbound/sources/warehouse/poll', ['_token' => new FormGuard('test')->token('inbound_poll', 'warehouse')]);
        self::assertResponseRedirects('/switchyard/tollbooth/inbound/sources/warehouse?polled=1', 303);
        $this->client->followRedirect();
        self::assertStringContainsString('Polled: 1 new reception.', (string) $this->client->getResponse()->getContent());

        $reception = $this->store()->find(new ReceptionQuery('warehouse'))[0];
        $this->client->request('GET', '/switchyard/tollbooth/inbound/receptions/'.$reception->id, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertStringContainsString('<span role="columnheader" class="sy-m">qty</span>', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/switchyard/tollbooth/inbound/sources/carrier/poll', ['_token' => new FormGuard('test')->token('inbound_poll', 'carrier')]);
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function eachPartnerGetsAnInboundSectionOnTheSuitePartnerPage(): void
    {
        if (!class_exists(\Switchyard\Kit\Partner\PartnerDirectory::class)) {
            self::markTestSkipped('The partner pages come with switchyard-kit 1.3.');
        }
        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_p1"}');
        RecordingHandler::$failing = false;

        $this->client->request('GET', '/switchyard/partners', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['carrier', 'bank', 'supplier', 'warehouse'] as $partner) {
            self::assertStringContainsString('/switchyard/partners/'.$partner, $html, $partner);
        }

        $this->client->request('GET', '/switchyard/partners/carrier', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Inbound', $html);
        self::assertStringContainsString('carrier (webhook)', $html);
        self::assertStringContainsString('carrier · 1 reception failed or quarantined in the last 24 h, to replay.', $html);
        self::assertStringContainsString('/switchyard/tollbooth/inbound/sources/carrier', $html);
    }

    #[Test]
    public function aWebhookPageShowsItsCallsAsAnEndpointPageDoes(): void
    {
        $this->carrier('{"id":"evt_s1"}');
        $this->client->request('POST', '/hooks/carrier', server: ['HTTP_X_SIGNATURE' => 'sha256=forged'], content: '{"id":"evt_s2"}');

        $this->client->request('GET', '/switchyard/tollbooth/inbound/sources/carrier?range=1h', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('id="tab-stats"', $html);
        self::assertMatchesRegularExpression('#Calls 1h</div><div class="v">2</div>#', $html);
        self::assertMatchesRegularExpression('#Refused</div><div class="v bad">1</div>#', $html);
        self::assertStringContainsString('Latest calls', $html);
        self::assertStringContainsString('signature mismatch', $html);
        self::assertStringNotContainsString('Top consumers', $html);

        $this->client->request('GET', '/switchyard/tollbooth/inbound/sources/warehouse');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('id="tab-stats"', (string) $this->client->getResponse()->getContent());
    }

    #[Test]
    public function anAgentGoesFromASourceToItsFailedReceptionAndFromAnEndpointToItsCalls(): void
    {
        if (!interface_exists(AgentToolInterface::class)) {
            self::markTestSkipped('The agent tools need switchyard-kit 1.10.');
        }
        $this->carrier('{"id":"evt_a1"}');
        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_a2"}');
        RecordingHandler::$failing = false;
        $failed = $this->store()->find(new ReceptionQuery('carrier', [ReceptionState::Failed]))[0]->id;
        $now = new \DateTimeImmutable(TestKernel::NOW);
        $calls = self::getContainer()->get(DoctrineCallStorage::class);
        $groups = self::getContainer()->get(GroupCatalog::class);
        $router = self::getContainer()->get('router');
        $sources = self::getContainer()->get(SourceRegistry::class);
        \assert($calls instanceof DoctrineCallStorage && $groups instanceof GroupCatalog && $router instanceof UrlGeneratorInterface && $sources instanceof SourceRegistry);
        $endpoint = $groups->endpoints($groups->names()[0])[0];
        foreach ([200, 200, 503] as $i => $status) {
            $at = ($now->getTimestamp() - 300 + $i) * 1000;
            $calls->record(new CallRecord(CallRecord::newId($at), $at, $endpoint->name, $endpoint->group, $endpoint->method, '/', $status, 40.0, 'acme', 'Acme ERP', 'api_key', error: 503 === $status ? 'The stock service did not answer.' : null));
        }
        $context = AgentToolContext::for(baseUrl: 'https://app.example.com');

        $receptions = new ListReceptionsTool($this->store(), $sources, $router);
        $listed = $receptions->call(AgentToolArguments::of(['source' => 'tollbooth:source:carrier', 'problems_only' => true], $receptions->definition()->input, $now), $context)->text;
        self::assertStringContainsString('| [carrier](https://app.example.com/switchyard/tollbooth/inbound/sources/carrier) | webhook |', $listed);
        self::assertStringContainsString('| carrier | 1 failed, 1 handled |', $listed);
        self::assertStringContainsString('1 receptions, newest first.', $listed);
        self::assertStringContainsString('/inbound/receptions/'.$failed.') | carrier | failed |', $listed);
        self::assertStringContainsString('The warehouse is down.', $listed);

        $endpoints = new ListEndpointsTool($groups, $calls, $router, new MockClock($now));
        $listed = $endpoints->call(AgentToolArguments::of([], $endpoints->definition()->input, $now), $context)->text;
        self::assertMatchesRegularExpression('/^\| \['.preg_quote($endpoint->method, '/').' [^]]+\]\([^)]+\) \| [^|]+ \| 3 \| 0 \| 1 \| 0 \| 33\.3 % \|/m', $listed, 'the endpoint with a server error comes first');

        $requests = new ListRequestsTool($calls, $router);
        $listed = $requests->call(AgentToolArguments::of(['status_class' => '5xx'], $requests->definition()->input, $now), $context)->text;
        self::assertStringContainsString('1 calls, newest first.', $listed);
        self::assertStringContainsString('| 503 | 40 | Acme ERP | `tollbooth:call:', $listed);
        self::assertStringContainsString('The stock service did not answer.', $listed);

        $this->expectException(AgentToolFailure::class);
        $receptions->call(AgentToolArguments::of(['source' => 'nowhere'], $receptions->definition()->input, $now), $context);
    }

    private function carrier(string $body): void
    {
        $this->client->request('POST', '/hooks/carrier', server: ['HTTP_X_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, 'carrier-secret')], content: $body);
    }

    private function store(): ReceptionStoreInterface
    {
        $store = self::getContainer()->get(ReceptionStoreInterface::class);
        self::assertInstanceOf(ReceptionStoreInterface::class, $store);

        return $store;
    }
}
