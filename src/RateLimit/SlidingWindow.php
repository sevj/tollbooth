<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit;

use Tollbooth\Core\Metadata\Limit;

/**
 * A sliding window approximated by two clock-aligned windows: the calls counted in the current window, plus those
 * of the previous window weighted by the share of it that still overlaps the last <window> seconds.
 *
 * Everything is computed in integer milliseconds, scaled by the window length, so that this class and the Lua
 * script of SlidingWindowCounter reach the same decision without rounding errors.
 *
 * @internal
 */
final readonly class SlidingWindow
{
    private function __construct(
        /** Start of the current window, in seconds since the epoch. */
        public int $start,
        /** Window length, in milliseconds. */
        public int $size,
        /** Time elapsed in the current window, in milliseconds. */
        public int $elapsed,
    ) {
    }

    public static function at(\DateTimeImmutable $now, int $window): self
    {
        $milliseconds = (int) $now->format('Uv');
        $start = intdiv(intdiv($milliseconds, 1000), $window) * $window;

        return new self($start, $window * 1000, $milliseconds - $start * 1000);
    }

    /**
     * Milliseconds a counter of the current window must live: it is the previous window until the next one ends.
     */
    public function ttl(): int
    {
        return 2 * $this->size - $this->elapsed + 1000;
    }

    public function accepts(int $limit, int $previous, int $current): bool
    {
        return $this->weighted($previous, $current) < $limit * $this->size;
    }

    /**
     * Calls that can still be made now: each is accepted while the weighted count is below the limit.
     */
    public function remaining(int $limit, int $previous, int $current): int
    {
        $room = $limit * $this->size - $this->weighted($previous, $current);

        return $room > 0 ? intdiv($room + $this->size - 1, $this->size) : 0;
    }

    /**
     * Seconds, at least 1, until the next call is accepted when none remains, otherwise until every counted call
     * stops weighing and the whole quota is back, assuming no other call is counted meanwhile.
     */
    public function resetIn(int $limit, int $previous, int $current): int
    {
        $left = $this->size - $this->elapsed;
        if ($this->remaining($limit, $previous, $current) > 0) {
            $milliseconds = $current > 0 ? $left + $this->size : $left;
        } elseif ($current < $limit) {
            // previous * (left - d) + current * size < limit * size, solved for the smallest whole d.
            $milliseconds = $left - self::ceilDiv(($limit - $current) * $this->size, $previous) + 1;
        } else {
            // In the next window, the current calls become the previous ones and fade out in turn.
            $milliseconds = $left + $this->size - self::ceilDiv($limit * $this->size, $current) + 1;
        }

        return max(1, intdiv($milliseconds + 999, 1000));
    }

    public function state(Limit $limit, int $previous, int $current, bool $accepted): LimitState
    {
        return new LimitState(
            $limit->name,
            $limit->limit,
            $limit->window,
            $this->remaining($limit->limit, $previous, $current),
            $this->resetIn($limit->limit, $previous, $current),
            $accepted,
        );
    }

    private function weighted(int $previous, int $current): int
    {
        return $previous * ($this->size - $this->elapsed) + $current * $this->size;
    }

    private static function ceilDiv(int $dividend, int $divisor): int
    {
        return intdiv($dividend + $divisor - 1, $divisor);
    }
}
