<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Ui\Chart\DayPulse;
use Tollbooth\Dashboard\Home\HomeProblemView;
use Tollbooth\Dashboard\Home\HomeRowView;
use Tollbooth\Dashboard\Home\HomeStatusView;

final class HomeStatusViewTest extends TestCase
{
    public function testAFailureMakesTheVerdictAndTheOldestLeadsTheList(): void
    {
        $view = HomeStatusView::of([
            self::problem('orders', '2026-11-30 10:00', '/inbound'),
            self::problem('POST /things', '2026-11-30 09:00', '/endpoints'),
        ], self::pulse([10 => 3]), 40, 3, true, true, []);

        self::assertSame(HomeStatusView::FAILING, $view->state());
        self::assertSame(['POST /things', 'orders'], array_map(static fn (HomeProblemView $p): string => $p->label(), $view->problems()));
        self::assertEquals(new \DateTimeImmutable('2026-11-30 09:00'), $view->failingSince());
        self::assertSame('/endpoints', $view->screen());
        self::assertSame(0, $view->harmlessFailures(), 'a failure to handle is not harmless');
    }

    public function testTheListsShowFiveLinesTheLatestComingInFirst(): void
    {
        $problems = array_map(static fn (int $i): HomeProblemView => self::problem('P'.$i, '2026-11-30 10:0'.$i, '/'), range(1, 7));
        $rows = array_map(static fn (int $i): HomeRowView => new HomeRowView('R'.$i, 'handled', new \DateTimeImmutable('2026-11-30 11:0'.$i), '/r'.$i, 'ok'), range(1, 7));

        $view = HomeStatusView::of($problems, self::pulse(), 0, 0, true, true, $rows);

        self::assertCount(7, $view->problems());
        self::assertSame(['P1', 'P2', 'P3', 'P4', 'P5'], array_map(static fn (HomeProblemView $p): string => $p->label(), $view->shownProblems()));
        self::assertSame(['R7', 'R6', 'R5', 'R4', 'R3'], array_map(static fn (HomeRowView $r): string => $r->name(), $view->rows()));
    }

    public function testTheCalmCountsTheFailuresNobodyHasToHandle(): void
    {
        $view = HomeStatusView::of([], self::pulse([10 => 2, 11 => 1]), 72, 0, true, false, []);

        self::assertSame(HomeStatusView::CALM, $view->state());
        self::assertSame(3, $view->harmlessFailures());
        self::assertNull($view->screen());
    }

    public function testThePageSpeaksOfWhatIsDeclared(): void
    {
        self::assertSame('apis', HomeStatusView::of([], self::pulse(), 0, 0, true, false, [])->scope());
        self::assertSame('sources', HomeStatusView::of([], self::pulse(), 0, 0, false, true, [])->scope());
        self::assertSame('both', HomeStatusView::of([], self::pulse(), 0, 0, true, true, [])->scope());
    }

    public function testNothingDeclaredIsEmpty(): void
    {
        self::assertSame(HomeStatusView::EMPTY, HomeStatusView::of([], self::pulse(), 0, 0, false, false, [])->state());
    }

    private static function problem(string $label, string $at, string $screen): HomeProblemView
    {
        return new HomeProblemView($label, null, new \DateTimeImmutable($at), '/'.$label, $screen);
    }

    /**
     * @param array<int, int> $failed
     */
    private static function pulse(array $failed = []): DayPulse
    {
        return new DayPulse(new \DateTimeImmutable('2026-11-30 14:30'), [9 => 40, 10 => 20, 11 => 12], $failed);
    }
}
