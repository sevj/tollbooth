<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit;

use Tollbooth\Core\Metadata\Limit;

/**
 * Counts the calls of one consumer against one limit. The bundle picks the implementation when the container
 * is built: FixedWindowCounter on a cache pool by default, SlidingWindowCounter on Redis.
 *
 * @internal
 */
interface CounterInterface
{
    /**
     * Counts one call, unless the limit is reached: the state then says it was refused and nothing was counted.
     */
    public function hit(string $consumer, Limit $limit): LimitState;

    /**
     * Gives back a call counted by hit(), never going below zero.
     */
    public function refund(string $consumer, Limit $limit): LimitState;
}
