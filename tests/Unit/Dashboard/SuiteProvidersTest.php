<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Activity\ActivityEntry;
use Switchyard\Kit\Health\HealthCheck;
use Switchyard\Kit\Health\HealthFact;
use Switchyard\Kit\Health\HealthProbe;
use Switchyard\Kit\Health\HealthStatus as SuiteStatus;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Search\SearchQuery;
use Switchyard\Kit\Search\SearchResult;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Changes\CurrentContract;
use Tollbooth\Changes\SnapshotStore;
use Tollbooth\Core\Health\CheckResult;
use Tollbooth\Core\Health\Finding;
use Tollbooth\Core\Health\FindingProviderInterface;
use Tollbooth\Core\Health\HealthCheckInterface;
use Tollbooth\Core\Metadata\EndpointRegistry;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\Changes\ContractChanges;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Map\Thresholds;
use Tollbooth\Dashboard\Suite\TollboothActivityProvider;
use Tollbooth\Dashboard\Suite\TollboothHealthDetails;
use Tollbooth\Dashboard\Suite\TollboothHealthProvider;
use Tollbooth\Dashboard\Suite\TollboothSearchProvider;
use Tollbooth\Dashboard\Suite\TollboothSummaryProvider;
use Tollbooth\Health\HealthRouteProvider;
use Tollbooth\Health\HealthRunner;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\LatencyHistogram;
use Tollbooth\Monitoring\Stats;

final class SuiteProvidersTest extends TestCase
{
    private const string NOW = '2026-11-28 15:00:00';

    public function testTheSummaryShowsTodaysTrafficThenFailingEndpointsAndKeysAboutToExpire(): void
    {
        $calls = self::calls([
            new Stats('tollbooth_list_orders', 'default', 900, 10, 0, 0, 0.0, 0.0, array_fill(0, LatencyHistogram::buckets(), 0)),
            new Stats('tollbooth_get_order', 'default', 100, 30, 10, 0, 0.0, 0.0, array_fill(0, LatencyHistogram::buckets(), 0)),
        ]);
        $summary = new TollboothSummaryProvider(new DashboardAccess(), self::catalog(), new Thresholds(), self::urls(), self::translator('fr'), $calls, self::keys(), null, 14, new MockClock(self::NOW));

        $result = $summary->summary();

        self::assertSame(['Requêtes aujourd\'hui', 'Taux d\'erreur', 'Clés d\'API actives'], array_map(static fn ($figure): string => $figure->label, $result->figures));
        self::assertSame(["1\u{202F}000", '5%', '2'], array_map(static fn ($figure): string => $figure->value, $result->figures));
        self::assertNull($result->figures[1]->tone);
        self::assertSame([
            'GET /api/orders/{id} en échec, 40% d\'erreurs aujourd\'hui',
            'La clé partner expire bientôt',
        ], array_map(static fn ($line): string => $line->text, $result->lines));
        self::assertSame('/switchyard/tollbooth/apis/default/endpoints/get_order', $result->lines[0]->url);
        self::assertSame(Tone::Warning, $result->lines[1]->tone);
        self::assertEquals(new \DateTimeImmutable('2026-12-05'), $result->lines[1]->at);
    }

    public function testTheSummaryCountsEndpointsWithoutMonitoringAndHidesFromUsersWithoutTheViewerRole(): void
    {
        $summary = new TollboothSummaryProvider(new DashboardAccess(), self::catalog(), new Thresholds(), self::urls(), self::translator(), clock: new MockClock(self::NOW));
        self::assertSame(['Endpoints' => '3'], array_column(array_map(static fn ($figure): array => [$figure->label, $figure->value], $summary->summary()->figures), 1, 0));

        $hidden = new TollboothSummaryProvider(self::denied(), self::catalog(), new Thresholds(), self::urls(), self::translator(), keys: self::keys());
        self::assertSame([], $hidden->summary()->figures);
    }

    public function testActivityMergesIssuedAndExpiredKeysWithContractSnapshotsNewestFirst(): void
    {
        $directory = sys_get_temp_dir().'/tollbooth-tests/suite-snapshots';
        (new Filesystem())->remove($directory);
        $store = new SnapshotStore($directory);
        $path = ['paths' => ['/orders' => ['get' => ['operationId' => 'tollbooth_list_orders', 'responses' => ['200' => ['description' => 'OK']]]]]];
        $store->save('1.0.0', ['default' => ['openapi' => '3.1.0', ...$path]], new \DateTimeImmutable('2026-11-01 10:00'));
        $store->save('1.1.0', ['default' => ['openapi' => '3.1.0', 'paths' => []]], new \DateTimeImmutable('2026-11-26 10:00'));
        $contract = (new \ReflectionClass(CurrentContract::class))->newInstanceWithoutConstructor();
        $activity = new TollboothActivityProvider(new DashboardAccess(), self::catalog(), self::urls(), self::translator(), self::keys(), new ContractChanges($contract, $store), new MockClock(self::NOW));

        $entries = [...$activity->recent(10)];

        self::assertSame([
            'Contract 1.1.0 recorded, 1 breaking change',
            'API key reporting-tool issued',
            'API key legacy expired',
            'Contract 1.0.0 recorded, the first snapshot',
        ], array_map(static fn (ActivityEntry $entry): string => $entry->text, $entries));
        self::assertSame(Tone::Bad, $entries[0]->tone);
        self::assertSame('/switchyard/tollbooth/consumers/k1', $entries[1]->url);
        self::assertCount(2, [...$activity->recent(2)]);
    }

    public function testSearchFindsEndpointsByPathOrOperationAndKeysByNameOrPublicId(): void
    {
        $search = new TollboothSearchProvider(new DashboardAccess(), self::catalog(), self::urls(), self::translator(), self::keys(), clock: new MockClock(self::NOW));
        $find = static fn (string $text, int $limit = 5): array => array_map(
            static fn (SearchResult $result): string => $result->type.': '.$result->label,
            [...$search->search(SearchQuery::within($text, $limit, 1000))],
        );

        self::assertSame(['Endpoints: GET /api/orders', 'Endpoints: GET /api/orders/{id}', 'Endpoints: DELETE /api/orders/{id}'], $find('/api/orders'));
        self::assertSame(['Endpoints: GET /api/orders/{id}'], $find('tollbooth_get_order'));
        self::assertSame(['Endpoints: GET /api/orders'], $find('orders', 1));
        self::assertSame(['API keys: partner'], $find('k2'));
        self::assertSame([], $find('secret-hash'));
        self::assertSame([], [...(new TollboothSearchProvider(self::denied(), self::catalog(), self::urls(), self::translator(), self::keys()))->search(SearchQuery::within('orders', 5, 1000))]);
    }

    public function testHealthChecksKeepTheirIdsAndGetTranslatedLabelsAndDetails(): void
    {
        $check = static fn (string $name, CheckResult $result): HealthCheckInterface => new readonly class($name, $result) implements HealthCheckInterface {
            public function __construct(private string $name, private CheckResult $result)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function check(): CheckResult
            {
                return $this->result;
            }
        };
        $runner = new HealthRunner(
            [
                $check('plan_storage', CheckResult::warning('No rate limit plan exists yet.', 'plan_storage.none')),
                $check('metadata', CheckResult::ok('3 endpoints compiled in 1 group.', 'metadata.ok', ['%count%' => 3, '%groups%' => 1])),
            ],
            [$check('external_service', CheckResult::ok('Answered 200.'))],
            [new class implements FindingProviderInterface {
                public function findings(): iterable
                {
                    yield new Finding('The API key of "acme" expires in 3 days, on 2026-12-03.', true);
                    yield new Finding('Endpoint GET /things was never called.');
                }
            }],
            ['tollbooth' => '1.0', 'rate_limit' => 'off'],
        );

        $checks = [...(new TollboothHealthProvider($runner, self::urls(), self::translator('fr')))->checks()];

        self::assertSame(['plan_storage', 'metadata', 'external_service', 'finding.1', 'finding.2'], array_map(static fn (HealthCheck $check): string => $check->id, $checks));
        self::assertSame(['Plans de limitation', 'Métadonnées des endpoints', 'External service', 'Constat', 'Constat'], array_map(static fn (HealthCheck $check): string => $check->label, $checks));
        self::assertSame([
            'Aucun plan de limitation n\'existe encore, les appels ne sont donc pas limités. Créez des plans depuis le tableau de bord.',
            '3 endpoints compilés, groupes : 1.',
            'Answered 200.',
            'The API key of "acme" expires in 3 days, on 2026-12-03.',
            'Endpoint GET /things was never called.',
        ], array_map(static fn (HealthCheck $check): ?string => $check->detail, $checks));
        self::assertSame([SuiteStatus::Warning, SuiteStatus::Info], [$checks[3]->status, $checks[4]->status], 'a finding is worth a look, or for information');
        self::assertIsFloat($checks[0]->durationMs, 'each check says how long it took');
        self::assertNull($checks[3]->durationMs);
    }

    public function testTheHealthDetailsGiveTheHeadlineFactsAndProbes(): void
    {
        $runner = new HealthRunner([], [], [], ['tollbooth' => '1.0', 'rate_limit' => 'off']);
        $routes = (new DashboardRouteProvider())->routes();
        $routes->addCollection((new HealthRouteProvider())->routes());
        $details = new TollboothHealthDetails(self::catalog(), new UrlGenerator($routes, new RequestContext()), self::translator('fr'), $runner);

        self::assertSame('tollbooth', $details->product());
        self::assertSame(['1 API'], $details->headline(), 'no inbound board: the APIs only');
        self::assertSame(['tollbooth' => '1.0', 'rate limit' => 'off', 'api default' => '3 endpoints'], array_column(array_map(static fn (HealthFact $fact): array => [$fact->label, $fact->value], $details->facts()), 1, 0));
        self::assertSame([
            ['GET', '/_tollbooth/health/live', '200 tant que PHP répond'],
            ['GET', '/_tollbooth/health/ready', '503 seulement quand un contrôle est critique'],
            ['GET', '/_tollbooth/health.json', 'le rapport, avec son détail pour une sonde qui envoie le jeton'],
        ], array_map(static fn (HealthProbe $probe): array => [$probe->method, $probe->url, $probe->meaning], $details->probes()));
    }

    public function testRankPrefersAMatchAtTheStart(): void
    {
        self::assertSame(0, TollboothSearchProvider::rank('ord', 'Orders'));
        self::assertSame(1, TollboothSearchProvider::rank('der', 'Orders'));
        self::assertSame(0, TollboothSearchProvider::rank('ord', 'x-orders', 'orders'));
        self::assertNull(TollboothSearchProvider::rank('zzz', 'Orders'));
    }

    private static function catalog(): GroupCatalog
    {
        $endpoint = static fn (string $name, string $method, string $path): array => [
            'name' => $name, 'method' => $method, 'path' => $path, 'status' => 200, 'serviceId' => $name, 'class' => self::class, 'file' => __FILE__,
            'requirements' => [], 'group' => 'default', 'envelope' => 'plain', 'case' => 'preserve', 'auth' => ['anonymous'], 'scopes' => [], 'limits' => [], 'deprecation' => null,
        ];

        return new GroupCatalog(new EndpointRegistry([
            $endpoint('list_orders', 'GET', '/orders'),
            $endpoint('get_order', 'GET', '/orders/{id}'),
            $endpoint('delete_order', 'DELETE', '/orders/{id}'),
        ]), [], '/api');
    }

    private static function urls(): UrlGenerator
    {
        return new UrlGenerator((new DashboardRouteProvider())->routes(), new RequestContext());
    }

    private static function translator(string $locale = 'en'): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'fr'] as $language) {
            $translator->addResource('yaml', \dirname(__DIR__, 3).'/src/Dashboard/Resources/translations/tollbooth.'.$language.'.yaml', $language, 'tollbooth');
        }

        return $translator;
    }

    private static function denied(): DashboardAccess
    {
        return new DashboardAccess(DashboardAccess::ROLES, new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                return false;
            }
        });
    }

    private static function keys(): ListableApiKeyProviderInterface
    {
        return new class implements ListableApiKeyProviderInterface {
            public function find(string $id): ?ApiKey
            {
                return null;
            }

            public function all(): iterable
            {
                yield new ApiKey('k1', 'reporting-tool', 'secret-hash', createdAt: new \DateTimeImmutable('2026-11-20 09:00'));
                yield new ApiKey('k2', 'partner', 'secret-hash', plan: 'pro', expiresAt: new \DateTimeImmutable('2026-12-05'));
                yield new ApiKey('k3', 'legacy', 'secret-hash', expiresAt: new \DateTimeImmutable('2026-11-10'));
            }
        };
    }

    /**
     * @param list<Stats> $endpoints
     */
    private static function calls(array $endpoints): CallReaderInterface
    {
        return new readonly class($endpoints) implements CallReaderInterface {
            /**
             * @param list<Stats> $endpoints
             */
            public function __construct(private array $endpoints)
            {
            }

            public function recent(CallQuery $query): array
            {
                return [];
            }

            public function find(string $id): ?CallRecord
            {
                return null;
            }

            public function series(int $from, int $to, ?CallQuery $filter = null): array
            {
                return [];
            }

            public function totals(int $from, int $to, string $by, ?CallQuery $filter = null): array
            {
                return 'endpoint' === $by ? $this->endpoints : [];
            }
        };
    }
}
