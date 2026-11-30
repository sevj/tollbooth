<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Tollbooth\Dashboard\Home\HomeLastView;
use Tollbooth\Dashboard\Home\HomeProblemView;
use Tollbooth\Dashboard\Home\HomeStatusView;

final class HomeStatusViewTest extends TestCase
{
    public function testAFailureWinsAndTheOldestLeadsTheButton(): void
    {
        $view = HomeStatusView::of([
            self::problem('orders', '2026-11-30 10:00', '/inbound'),
            self::problem('POST /things', '2026-11-30 09:00', '/endpoints'),
        ], [self::last('2026-11-30 11:00')], true, true);

        self::assertSame(HomeStatusView::FAILING, $view->state());
        self::assertSame(['POST /things', 'orders'], array_map(static fn (HomeProblemView $p): string => $p->label(), $view->problems()));
        self::assertEquals(new \DateTimeImmutable('2026-11-30 09:00'), $view->failingSince());
        self::assertSame('/endpoints', $view->screen());
    }

    public function testTheCalmNamesTheLatestOfTheLastCallAndTheLastReception(): void
    {
        $view = HomeStatusView::of([], [
            self::last('2026-11-30 10:00', HomeLastView::CALL),
            self::last('2026-11-30 11:00', HomeLastView::RECEPTION),
        ], true, true);

        self::assertSame(HomeStatusView::CALM, $view->state());
        self::assertSame(HomeLastView::RECEPTION, $view->last()?->kind());
        self::assertSame('both', $view->scope());
        self::assertNull($view->screen());
    }

    public function testTheCalmSpeaksOfWhatIsDeclared(): void
    {
        self::assertSame('apis', HomeStatusView::of([], [], true, false)->scope());
        self::assertSame('sources', HomeStatusView::of([], [], false, true)->scope());
        self::assertNull(HomeStatusView::of([], [], true, false)->last());
    }

    public function testNothingDeclaredIsEmpty(): void
    {
        self::assertSame(HomeStatusView::EMPTY, HomeStatusView::of([], [], false, false)->state());
    }

    private static function problem(string $label, string $at, string $screen): HomeProblemView
    {
        return new HomeProblemView($label, null, new \DateTimeImmutable($at), '/'.$label, $screen);
    }

    private static function last(string $at, string $kind = HomeLastView::CALL): HomeLastView
    {
        return new HomeLastView($kind, 'GET /things', new \DateTimeImmutable($at), '/requests');
    }
}
