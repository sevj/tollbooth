<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Monitoring;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tollbooth\Core\Metadata\EndpointRegistry;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;
use Tollbooth\Monitoring\Health\DeprecatedUsageFindings;
use Tollbooth\Monitoring\LatencyHistogram;
use Tollbooth\Monitoring\Stats;

final class DeprecatedUsageFindingsTest extends TestCase
{
    public function testOnlyTheDeprecatedEndpointsCalledHaveTheirConsumersRead(): void
    {
        $calls = new class implements CallReaderInterface {
            /**
             * @var list<array{string, ?string}>
             */
            public array $reads = [];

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
                $this->reads[] = [$by, $filter?->endpoint];
                $stats = static fn (string $key, string $label): Stats => new Stats($key, $label, 3, 0, 0, 0, 3.0, 1.0, array_fill(0, LatencyHistogram::buckets(), 0));

                return 'endpoint' === $by ? [$stats('tollbooth_current', 'default'), $stats('tollbooth_old_1', 'default')] : [$stats('key-1', 'acme')];
            }
        };
        $endpoint = static fn (string $name, bool $deprecated): array => [
            'name' => $name, 'method' => 'GET', 'path' => '/'.$name, 'status' => 200, 'serviceId' => $name, 'class' => self::class, 'file' => __FILE__,
            'requirements' => [], 'group' => 'default', 'envelope' => 'plain', 'case' => 'preserve', 'auth' => ['anonymous'], 'scopes' => [], 'limits' => [],
            'deprecation' => $deprecated ? ['since' => 0, 'sunset' => null, 'link' => null] : null,
        ];
        $registry = new EndpointRegistry([$endpoint('current', false), $endpoint('old_1', true), $endpoint('old_2', true), $endpoint('old_3', true)]);

        $findings = [...new DeprecatedUsageFindings($calls, $registry, clock: new MockClock('2026-12-04 12:00:00'))->findings()];

        self::assertCount(1, $findings);
        self::assertSame('GET /old_1 is deprecated and was called 3 times in 7 days by acme.', $findings[0]->message);
        self::assertSame([['endpoint', null], ['consumer', 'tollbooth_old_1']], $calls->reads);
    }
}
