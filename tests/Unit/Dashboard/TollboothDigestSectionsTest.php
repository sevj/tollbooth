<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Digest\DigestPeriod;
use Switchyard\Contracts\Reference\Tone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Tollbooth\Core\Metadata\EndpointRegistry;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Suite\TollboothDigestSections;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\LatencyHistogram;
use Tollbooth\Monitoring\Stats;

final class TollboothDigestSectionsTest extends TestCase
{
    public function testThePeriodSumsUpTheCallsAndNamesTheFailingTheDeprecatedAndTheThrottled(): void
    {
        $latency = array_fill(0, LatencyHistogram::buckets(), 0);
        $latency[0] = 100;
        $section = $this->sections(self::calls(
            [
                new Stats('tollbooth_list_orders', 'default', 100, 4, 0, 0, 500.0, 9.0, $latency),
                new Stats('tollbooth_get_order', 'default', 20, 0, 3, 0, 10.0, 2.0, $latency),
                new Stats('tollbooth_gone', 'default', 7, 0, 0, 0, 10.0, 2.0, $latency),
            ],
            [new Stats('key-1', 'web-shop', 300, 30, 0, 30, 0.0, 0.0, $latency)],
        ))->digestSection(TollboothDigestSections::API, $this->period(), 'en');

        self::assertNotNull($section);
        self::assertSame(Tone::Bad, $section->tone);
        self::assertSame(2, $section->count, 'a route no longer declared is left out');
        self::assertSame(['120', '3', '4'], array_map(static fn ($fact): string => $fact->value, \array_slice($section->facts, 0, 3)));
        self::assertNotNull($section->table);
        self::assertSame('GET /api/orders/{id}', $section->table->rows[0]->cells[0]->text, 'the server errors first');
        self::assertSame('/tollbooth_dashboard_endpoint?group=default&name=get_order', $section->table->rows[0]->cells[0]->url);
        self::assertSame(['dashboard.suite.digest.deprecated', 'dashboard.suite.digest.quota'], array_map(static fn ($card): string => $card->title, $section->cards));
    }

    public function testAPeriodWithoutCallHasNothingToSay(): void
    {
        self::assertNull($this->sections(self::calls([], []))->digestSection(TollboothDigestSections::API, $this->period(), 'en'));
        self::assertNull($this->sections(self::calls([], []))->digestSection('tollbooth.unknown', $this->period(), 'en'));
    }

    private function sections(CallReaderInterface $calls): TollboothDigestSections
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => '/'.$route.([] === $parameters ? '' : '?'.http_build_query($parameters)));

        return new TollboothDigestSections(self::catalog(), $calls, new IdentityTranslator(), $urls);
    }

    private function period(): DigestPeriod
    {
        return new DigestPeriod(new \DateTimeImmutable('2026-12-09 00:00'), new \DateTimeImmutable('2026-12-10 00:00'), 'Europe/Paris');
    }

    /**
     * @param list<Stats> $endpoints
     * @param list<Stats> $consumers
     */
    private static function calls(array $endpoints, array $consumers): CallReaderInterface
    {
        return new class($endpoints, $consumers) implements CallReaderInterface {
            /**
             * @param list<Stats> $endpoints
             * @param list<Stats> $consumers
             */
            public function __construct(private array $endpoints, private array $consumers)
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
                return 'endpoint' === $by ? $this->endpoints : $this->consumers;
            }
        };
    }

    private static function catalog(): GroupCatalog
    {
        $sunset = (new \DateTimeImmutable('2027-03-01'))->getTimestamp();
        $endpoint = static fn (string $name, string $path): array => [
            'name' => $name, 'method' => 'GET', 'path' => $path, 'status' => 200, 'serviceId' => $name, 'class' => self::class, 'file' => __FILE__,
            'requirements' => [], 'group' => 'default', 'envelope' => 'plain', 'case' => 'preserve', 'auth' => ['anonymous'], 'scopes' => [], 'limits' => [], 'deprecation' => 'get_order' === $name ? ['since' => 0, 'sunset' => $sunset, 'link' => null] : null,
        ];

        return new GroupCatalog(new EndpointRegistry([$endpoint('list_orders', '/orders'), $endpoint('get_order', '/orders/{id}')]), [], '/api');
    }
}
