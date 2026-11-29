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
        self::assertStringContainsString('/switchyard/tollbooth/apis/default/endpoints/get_thing', $html);
    }

    public function testTheSuiteSearchFindsEndpointsAndKeysButNeverMatchesASecret(): void
    {
        $client = $this->monitoredClient();
        $secret = $this->issueKey('reporting-tool', '2026-11-20 09:00');

        $client->request('GET', '/switchyard/search?q=report&format=json', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $groups = $this->json($client)['groups'] ?? null;
        self::assertIsArray($groups);
        self::assertSame(['API keys'], array_column($groups, 'type'));
        self::assertStringContainsString('"label":"reporting-tool"', (string) $client->getResponse()->getContent());

        $client->request('GET', '/switchyard/search?q=/api/things/&format=json', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $body = $this->json($client);
        self::assertSame(['Endpoints'], array_column(\is_array($body['groups'] ?? null) ? $body['groups'] : [], 'type'));
        self::assertStringContainsString('"label":"GET \/api\/things\/{id}"', (string) $client->getResponse()->getContent());

        $client->request('GET', '/switchyard/search?format=json&q='.substr($secret, 0, 12));
        self::assertSame(0, $this->json($client)['count'] ?? null);
    }

    public function testTheSuiteSearchLeavesTollboothOutForUsersWithoutItsRoles(): void
    {
        $client = self::createClient(['environment' => 'roles']);
        $count = static function (string $user) use ($client): mixed {
            $client->request('GET', '/switchyard/search?q=things&format=json', server: ['PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => 'secret']);
            $body = json_decode((string) $client->getResponse()->getContent(), true);

            return \is_array($body) ? $body['count'] : null;
        };

        self::assertSame(5, $count('viewer'));
        self::assertSame(0, $count('stranger'));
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
