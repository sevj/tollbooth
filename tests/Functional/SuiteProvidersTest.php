<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ApiKeyFormat;
use Tollbooth\Auth\Doctrine\DoctrineApiKeyStore;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;
use Tollbooth\RateLimit\Doctrine\DoctrinePlanStore;
use Tollbooth\Tests\Fixtures\TestKernel;

final class SuiteProvidersTest extends FunctionalTestCase
{
    public function testTheSuiteHomeShowsTollboothsFiguresFailingEndpointsAndActivity(): void
    {
        $client = $this->monitoredClient();
        $this->issueKey('reporting-tool', '2026-11-20 09:00');
        for ($i = 0; $i < 20; ++$i) {
            $client->request('GET', '/api/things/404');
        }
        $client->request('GET', '/api/things/1');

        $client->request('GET', '/switchyard', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        foreach (['Requests today', '>21<', 'Error rate', '95.2%', 'Active API keys', 'GET /api/things/{id} failing, 95.2% errors today', 'API key reporting-tool issued'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringContainsString('/switchyard/tollbooth/default/endpoints/get_thing', $html);
    }

    private function issueKey(string $name, string $createdAt): string
    {
        $generated = ApiKeyFormat::generate();
        $store = self::getContainer()->get(DoctrineApiKeyStore::class);
        self::assertInstanceOf(DoctrineApiKeyStore::class, $store);
        $store->save(new ApiKey($generated['id'], $name, $generated['hash'], createdAt: new \DateTimeImmutable($createdAt)));

        return substr($generated['key'], -32);
    }

    private function monitoredClient(): KernelBrowser
    {
        (new Filesystem())->remove(TestKernel::monitoringDatabase());
        (new Filesystem())->mkdir(\dirname(TestKernel::monitoringDatabase()));
        $client = self::createClient(['environment' => 'monitoring']);
        foreach ([DoctrineCallStorage::class, DoctrineApiKeyStore::class, DoctrinePlanStore::class] as $class) {
            $service = self::getContainer()->get($class);
            self::assertTrue(method_exists($service, 'setup'));
            $service->setup();
        }

        return $client;
    }
}
