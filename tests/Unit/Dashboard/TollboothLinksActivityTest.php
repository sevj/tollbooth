<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Link\LinkActivity;
use Switchyard\Contracts\Reference\ObjectReference;
use Tollbooth\Dashboard\Suite\ReferencedObjects;
use Tollbooth\Dashboard\Suite\TollboothLinks;
use Tollbooth\Inbound\Channel;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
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

    public function testAReceptionAsACauseIsTheSourceItCameInBy(): void
    {
        $receptions = $this->createStub(ReceptionStoreInterface::class);
        $receptions->method('get')->willReturnCallback(static fn (string $id): ?Reception => 'r1' === $id
            ? new Reception('r1', 'hubspot', Channel::Webhook, ReceptionState::Handled, new \DateTimeImmutable(), null, 'f', 10, null, null)
            : null);
        $links = new TollboothLinks([], [], receptions: $receptions, objects: new ReferencedObjects($receptions));

        self::assertSame('tollbooth:source:hubspot', (string) $links->origin(new ObjectReference('tollbooth', 'reception', 'r1')));
        self::assertNull($links->origin(new ObjectReference('tollbooth', 'reception', 'gone')), 'a reception no longer kept');
        self::assertNull($links->origin(new ObjectReference('tollbooth', 'call', 'r1')), 'no call reader: no API');
        self::assertNull($links->origin(new ObjectReference('fluxx', 'run', 'r1')));
    }

    public function testTheReceptionsGivenFirstAreReadTogetherUntilTheReset(): void
    {
        $reception = new Reception('r1', 'hubspot', Channel::Webhook, ReceptionState::Handled, new \DateTimeImmutable(), null, 'f', 10, null, null);
        $receptions = $this->createMock(ReceptionStoreInterface::class);
        $receptions->expects(self::once())->method('getEach')->with(['r1', 'gone'])->willReturn(['r1' => $reception]);
        $receptions->expects(self::once())->method('get')->with('r1')->willReturn($reception);
        $objects = new ReferencedObjects($receptions);
        $links = new TollboothLinks([], [], receptions: $receptions, objects: $objects);

        $causes = [new ObjectReference('tollbooth', 'reception', 'r1'), new ObjectReference('tollbooth', 'reception', 'gone'), new ObjectReference('fluxx', 'run', 'r2')];
        $links->preload($causes);
        $links->preload($causes);

        self::assertSame('tollbooth:source:hubspot', (string) $links->origin($causes[0]));
        self::assertNull($links->origin($causes[1]), 'known to be gone: not looked up again');

        $objects->reset();
        self::assertSame('tollbooth:source:hubspot', (string) $links->origin($causes[0]));
    }
}
