<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Switchyard\Ui\Form\FormGuard;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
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
    }

    #[Test]
    public function theSourcesScreenListsEverySourceWorstFirstInBothLanguages(): void
    {
        $this->carrier('{"id":"evt_d1"}');

        $this->client->request('GET', '/switchyard/tollbooth/default/inbound', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['carrier', 'payments', 'warehouse', 'catalog', 'prices', 'support', 'orders'] as $source) {
            self::assertStringContainsString('/switchyard/tollbooth/default/inbound/sources/'.$source, $html);
        }
        self::assertStringContainsString('Last received 0 s ago; one is expected every 6 h.', $html);
        self::assertStringContainsString('Never polled', $html);
        self::assertLessThan(strpos($html, 'inbound/sources/carrier'), strpos($html, 'inbound/sources/warehouse'));

        $this->client->request('GET', '/switchyard/tollbooth/default/inbound', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertStringContainsString('Dernier envoi il y a 0 s', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Entrant', (string) $this->client->getResponse()->getContent());
    }

    #[Test]
    public function aFailedReceptionCanBeReadThenReplayedFromItsPage(): void
    {
        RecordingHandler::$failing = true;
        $this->carrier('{"id":"evt_d2","sku":"A1"}');
        $id = $this->store()->find(new ReceptionQuery('carrier'))[0]->id;
        RecordingHandler::$failing = false;

        foreach (['/switchyard/tollbooth/default/inbound/sources/carrier', '/switchyard/tollbooth/default/inbound/receptions?state=replay', '/switchyard/tollbooth/default/inbound/receptions?source=carrier'] as $page) {
            $this->client->request('GET', $page, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
            self::assertResponseIsSuccessful($page);
            self::assertStringContainsString('/inbound/receptions/'.$id, (string) $this->client->getResponse()->getContent(), $page);
        }

        $this->client->request('GET', '/switchyard/tollbooth/default/inbound/receptions/'.$id, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('The warehouse is down.', $html);
        self::assertStringContainsString('&quot;sku&quot;: &quot;A1&quot;', $html);
        self::assertStringContainsString('data-confirm="Handle this reception again?"', $html);
        self::assertStringContainsString('[redacted]', $html);

        $this->client->request('GET', '/switchyard/tollbooth/default/inbound/receptions/'.$id.'/content');
        self::assertResponseIsSuccessful();
        self::assertSame('{"id":"evt_d2","sku":"A1"}', $this->client->getInternalResponse()->getContent());

        $this->client->request('POST', '/switchyard/tollbooth/default/inbound/receptions/'.$id.'/replay', ['_token' => new FormGuard('test')->token('inbound_replay', $id)]);
        self::assertResponseRedirects('/switchyard/tollbooth/default/inbound/receptions/'.$id.'?replayed=handled', 303);
        self::assertSame(ReceptionState::Handled, $this->store()->get($id)?->state);

        $this->client->request('POST', '/switchyard/tollbooth/default/inbound/receptions/'.$id.'/replay', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function aFilesSourceCanBePolledFromItsPage(): void
    {
        $file = TestKernel::partnerDirectory().'/out/orders_7.csv';
        new Filesystem()->dumpFile($file, "id;qty\n7;1\n");
        touch($file, new \DateTimeImmutable(TestKernel::NOW)->getTimestamp() - 300);

        $this->client->request('POST', '/switchyard/tollbooth/default/inbound/sources/warehouse/poll', ['_token' => new FormGuard('test')->token('inbound_poll', 'warehouse')]);
        self::assertResponseRedirects('/switchyard/tollbooth/default/inbound/sources/warehouse?polled=1', 303);
        $this->client->followRedirect();
        self::assertStringContainsString('Polled: 1 new reception.', (string) $this->client->getResponse()->getContent());

        $reception = $this->store()->find(new ReceptionQuery('warehouse'))[0];
        $this->client->request('GET', '/switchyard/tollbooth/default/inbound/receptions/'.$reception->id, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertStringContainsString('<span role="columnheader" class="sy-m">qty</span>', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/switchyard/tollbooth/default/inbound/sources/carrier/poll', ['_token' => new FormGuard('test')->token('inbound_poll', 'carrier')]);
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
        self::assertStringContainsString('/switchyard/tollbooth/default/inbound/sources/carrier', $html);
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
