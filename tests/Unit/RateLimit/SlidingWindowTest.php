<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\RateLimit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tollbooth\Core\Metadata\Limit;
use Tollbooth\RateLimit\SlidingWindow;

final class SlidingWindowTest extends TestCase
{
    public function testTheWindowIsPlacedOnTheClockToTheMillisecond(): void
    {
        $window = SlidingWindow::at(new MockClock('2026-11-30 10:01:15.250', 'UTC')->now(), 60);

        self::assertSame([strtotime('2026-11-30 10:01:00 UTC'), 60000, 15250], [$window->start, $window->size, $window->elapsed]);
        self::assertSame(60000 - 15250 + 60000 + 1000, $window->ttl());
    }

    public function testThePreviousWindowWeighsByTheShareThatStillOverlaps(): void
    {
        // A quarter into the window, ten previous calls still weigh 7.5.
        $window = SlidingWindow::at(new MockClock('2026-11-30 10:01:15', 'UTC')->now(), 60);

        self::assertTrue($window->accepts(10, 10, 2));
        self::assertFalse($window->accepts(10, 10, 3));
        self::assertSame(2, $window->remaining(10, 10, 1));
        self::assertSame(1, $window->remaining(10, 10, 2));
        self::assertSame(0, $window->remaining(10, 10, 3));
    }

    public function testAClientCannotDoubleItsQuotaAcrossAWindowBoundary(): void
    {
        $clock = new MockClock('2026-11-30 10:00:59', 'UTC');
        $before = SlidingWindow::at($clock->now(), 60);
        self::assertTrue($before->accepts(10, 0, 9));

        // Ten calls at 10:00:59; one second into the next window they still weigh 9.83, so one call passes, not ten.
        $clock->sleep(2);
        $after = SlidingWindow::at($clock->now(), 60);
        self::assertTrue($after->accepts(10, 10, 0));
        self::assertFalse($after->accepts(10, 10, 1));
    }

    public function testARefusedCallIsToldWhenTheNextOneIsAccepted(): void
    {
        $limit = Limit::parse('10/minute', 'plan');
        $clock = new MockClock('2026-11-30 10:01:15', 'UTC');
        $window = SlidingWindow::at($clock->now(), 60);

        $state = $window->state($limit, 10, 3, false);
        self::assertSame([0, 4], [$state->remaining, $state->resetIn]);

        $clock->sleep(4);
        self::assertTrue(SlidingWindow::at($clock->now(), 60)->accepts(10, 10, 3));
        self::assertFalse(SlidingWindow::at(new MockClock('2026-11-30 10:01:18', 'UTC')->now(), 60)->accepts(10, 10, 3));
    }

    public function testAWindowFilledAloneWaitsForTheNextOne(): void
    {
        $limit = Limit::parse('10/minute', 'plan');
        $clock = new MockClock('2026-11-30 10:01:30', 'UTC');

        $state = SlidingWindow::at($clock->now(), 60)->state($limit, 0, 10, false);
        self::assertSame([0, 31], [$state->remaining, $state->resetIn]);

        $clock->sleep(31);
        self::assertTrue(SlidingWindow::at($clock->now(), 60)->accepts(10, 10, 0));
    }

    public function testWhileCallsRemainTheResetIsWhenTheWholeQuotaIsBack(): void
    {
        $limit = Limit::parse('10/minute', 'plan');
        $window = SlidingWindow::at(new MockClock('2026-11-30 10:01:15', 'UTC')->now(), 60);

        // The current calls weigh until the end of the next window, the previous ones until the end of this one.
        self::assertSame([8, 105], [$window->state($limit, 0, 2, true)->remaining, $window->state($limit, 0, 2, true)->resetIn]);
        self::assertSame([6, 45], [$window->state($limit, 6, 0, true)->remaining, $window->state($limit, 6, 0, true)->resetIn]);
        self::assertSame([10, 45], [$window->state($limit, 0, 0, true)->remaining, $window->state($limit, 0, 0, true)->resetIn]);
    }
}
