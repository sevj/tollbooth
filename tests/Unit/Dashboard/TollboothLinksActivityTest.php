<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Link\LinkActivity;
use Tollbooth\Dashboard\Suite\TollboothLinks;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\Stats;

final class TollboothLinksActivityTest extends TestCase
{
    public function testAKeyUsedOnAnotherApiThanItsOwnIsNoTraffic(): void
    {
        $calls = $this->createStub(CallReaderInterface::class);
        $calls->method('recent')->willReturn([]);
        // web-shop opens shop; it called wholesale once, which Tollbooth refused (403).
        $calls->method('totals')->willReturnCallback(static fn (int $from, int $to, string $by, ?CallQuery $filter = null): array => match ($filter?->group) {
            'shop' => [new Stats('webshop', 'web-shop', 10, 0, 0, 0, 0.0, 0.0, [])],
            'wholesale' => [new Stats('webshop', 'web-shop', 1, 1, 0, 0, 0.0, 0.0, [])],
            default => [],
        });

        $links = new TollboothLinks(['shop', 'wholesale'], ['webshop' => ['end' => 'system:web_shop', 'api' => 'shop']], calls: $calls);
        $activity = iterator_to_array($links->activity(new \DateTimeImmutable('-1 hour')), false);

        self::assertSame(['system:web_shop|delivers|tollbooth:api:shop'], array_map(static fn (LinkActivity $activity): string => $activity->link->key(), $activity));
    }
}
