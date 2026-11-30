<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Signal\SignalState;
use Symfony\Component\Clock\MockClock;
use Tollbooth\Core\Metadata\EndpointRegistry;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Suite\ApiSignals;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\LatencyHistogram;
use Tollbooth\Monitoring\Stats;

final class ApiSignalsTest extends TestCase
{
    public function testTheApiTypesCarryAMeasureAndTheApisAndEndpoints(): void
    {
        $types = [];
        foreach (new ApiSignals(self::catalog(), self::calls([], []))->alertTypes() as $type) {
            $types[$type->id] = $type;
        }

        self::assertSame([ApiSignals::ERRORS, ApiSignals::LATENCY, ApiSignals::QUOTA], array_keys($types));
        self::assertSame(['%', 5.0], [$types[ApiSignals::ERRORS]->measure?->unit, $types[ApiSignals::ERRORS]->measure?->defaultThreshold]);
        self::assertSame(['default'], $types[ApiSignals::ERRORS]->attributes[0]->choices);
        self::assertSame(['list_orders', 'get_order'], $types[ApiSignals::LATENCY]->attributes[1]->choices);
        self::assertSame(['consumer'], array_map(static fn ($attribute): string => $attribute->name, $types[ApiSignals::QUOTA]->attributes));
    }

    public function testEachBusyEndpointGivesItsErrorRateAndLatencyAndEachThrottledConsumerItsRefusals(): void
    {
        $latency = array_fill(0, LatencyHistogram::buckets(), 0);
        $latency[0] = 100;
        $states = [...new ApiSignals(self::catalog(), self::calls(
            [
                new Stats('tollbooth_list_orders', 'default', 100, 0, 12, 0, 500.0, 9.0, $latency),
                new Stats('tollbooth_get_order', 'default', 5, 0, 5, 0, 10.0, 2.0, $latency),
            ],
            [
                new Stats('key-1', 'web-shop', 300, 30, 0, 30, 0.0, 0.0, $latency),
                new Stats('ip:10.0.0.1', 'ip:10.0.0.1', 10, 10, 0, 10, 0.0, 0.0, $latency),
            ],
        ), new MockClock('2026-11-29 15:00:00'))->states()];

        $byType = [];
        foreach ($states as $state) {
            self::assertInstanceOf(SignalState::class, $state);
            $byType[$state->type][] = $state;
        }

        self::assertCount(1, $byType[ApiSignals::ERRORS], 'An endpoint with fewer than 20 calls says nothing.');
        self::assertSame(12.0, $byType[ApiSignals::ERRORS][0]->value);
        self::assertSame(['api' => 'default', 'endpoint' => 'list_orders'], $byType[ApiSignals::ERRORS][0]->attributes);
        self::assertSame('tollbooth:endpoint:default/list_orders', (string) $byType[ApiSignals::ERRORS][0]->subject);
        self::assertCount(1, $byType[ApiSignals::LATENCY]);
        self::assertCount(1, $byType[ApiSignals::QUOTA], 'Anonymous callers are no consumer to alert on.');
        self::assertSame([30.0, ['consumer' => 'web-shop']], [$byType[ApiSignals::QUOTA][0]->value, $byType[ApiSignals::QUOTA][0]->attributes]);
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
        $endpoint = static fn (string $name, string $path): array => [
            'name' => $name, 'method' => 'GET', 'path' => $path, 'status' => 200, 'serviceId' => $name, 'class' => self::class, 'file' => __FILE__,
            'requirements' => [], 'group' => 'default', 'envelope' => 'plain', 'case' => 'preserve', 'auth' => ['anonymous'], 'scopes' => [], 'limits' => [], 'deprecation' => null,
        ];

        return new GroupCatalog(new EndpointRegistry([$endpoint('list_orders', '/orders'), $endpoint('get_order', '/orders/{id}')]), [], '/api');
    }
}
