<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Expectation;

use Cron\CronExpression;
use Psr\Clock\ClockInterface;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Source;

/**
 * Whether a source received what it should have: "every" wants one reception per period, "schedule" one
 * between two of its cron times. Late until the grace has passed, then missing.
 *
 * @internal
 */
final readonly class Expectations
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function state(Source $source): ExpectationState
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $last = $this->store->lastReceivedAt($source->name);

        if (null !== $source->expectEvery) {
            return $this->every($source, $now, $last, $source->expectEvery);
        }
        if (null !== $source->expectSchedule) {
            return $this->schedule($source, $now, $last, $source->expectSchedule);
        }

        return new ExpectationState(ExpectationStatus::None, 'No expectation.', lastReceivedAt: $last);
    }

    private function every(Source $source, \DateTimeImmutable $now, ?\DateTimeImmutable $last, int $every): ExpectationState
    {
        if (null === $last) {
            return new ExpectationState(ExpectationStatus::Late, \sprintf('Nothing received yet from %s; one is expected every %s.', $source->partner, self::span($every)), key: 'every.never', parameters: ['%partner%' => $source->partner, '%every%' => self::span($every)]);
        }

        $due = $last->modify(\sprintf('+%d seconds', $every));
        $age = $now->getTimestamp() - $last->getTimestamp();
        $status = match (true) {
            $age <= $every => ExpectationStatus::OnTime,
            $age <= $every + $source->expectGrace => ExpectationStatus::Late,
            default => ExpectationStatus::Missing,
        };

        return new ExpectationState($status, match ($status) {
            ExpectationStatus::OnTime => \sprintf('Last received %s ago; one is expected every %s.', self::span($age), self::span($every)),
            default => \sprintf('Nothing received from %s for %s; one is expected every %s.', $source->partner, self::span($age), self::span($every)),
        }, $due, $last, ExpectationStatus::OnTime === $status ? 'every.on_time' : 'every.late', ['%partner%' => $source->partner, '%age%' => self::span($age), '%every%' => self::span($every)]);
    }

    private function schedule(Source $source, \DateTimeImmutable $now, ?\DateTimeImmutable $last, string $schedule): ExpectationState
    {
        if (!class_exists(CronExpression::class)) {
            throw new \LogicException(\sprintf('The expectation of source "%s" is a cron schedule: run "composer require dragonmantank/cron-expression".', $source->name));
        }

        $cron = new CronExpression($schedule);
        $timezone = new \DateTimeZone($source->timezone);
        $local = $now->setTimezone($timezone);
        $due = \DateTimeImmutable::createFromInterface($cron->getPreviousRunDate($local, 0, true, $source->timezone));
        $windowStart = \DateTimeImmutable::createFromInterface($cron->getPreviousRunDate($due, 0, false, $source->timezone));

        if (null !== $last && $last > $windowStart) {
            $next = \DateTimeImmutable::createFromInterface($cron->getNextRunDate($local, 0, false, $source->timezone));

            return new ExpectationState(ExpectationStatus::OnTime, \sprintf('Received for %s; next one due by %s.', $due->format('D j M H:i'), $next->format('D j M H:i')), $next, $last, 'schedule.on_time', ['%due%' => $due->format('Y-m-d H:i'), '%next%' => $next->format('Y-m-d H:i')]);
        }

        $late = $now->getTimestamp() - $due->getTimestamp();
        $status = $late <= $source->expectGrace ? ExpectationStatus::Late : ExpectationStatus::Missing;

        return new ExpectationState($status, \sprintf('Nothing received from %s for %s (due by %s, %s ago).', $source->partner, $due->format('D j M H:i'), $due->format('H:i'), self::span($late)), $due, $last, 'schedule.missed', ['%partner%' => $source->partner, '%due%' => $due->format('Y-m-d H:i'), '%late%' => self::span($late)]);
    }

    private static function span(int $seconds): string
    {
        return match (true) {
            $seconds < 120 => $seconds.' s',
            $seconds < 7200 => intdiv($seconds, 60).' min',
            $seconds < 172800 => intdiv($seconds, 3600).' h',
            default => intdiv($seconds, 86400).' days',
        };
    }
}
