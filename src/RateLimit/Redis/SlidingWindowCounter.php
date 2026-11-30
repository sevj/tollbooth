<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit\Redis;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tollbooth\Core\Metadata\Limit;
use Tollbooth\RateLimit\CounterInterface;
use Tollbooth\RateLimit\LimitState;
use Tollbooth\RateLimit\SlidingWindow;

/**
 * Counts on Redis over sliding windows: one script per limit and per call, run atomically by Redis, so neither
 * a lock nor a second round trip is needed, and no increment is lost between servers.
 *
 * @internal
 */
final readonly class SlidingWindowCounter implements CounterInterface
{
    /*
     * KEYS: previous window, current window. ARGV: mode, limit, window size (ms), elapsed (ms), ttl (ms).
     * The decision mirrors SlidingWindow::accepts(); every number stays an integer below 2^53, exact in Lua.
     */
    private const string SCRIPT = <<<'LUA'
        local counts = redis.call('MGET', KEYS[1], KEYS[2])
        local previous = tonumber(counts[1]) or 0
        local current = tonumber(counts[2]) or 0
        if ARGV[1] == 'refund' then
            if current > 0 then
                current = redis.call('DECR', KEYS[2])
            end
            return {previous, current, 1}
        end
        local limit, size, elapsed = tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4])
        if previous * (size - elapsed) + current * size >= limit * size then
            return {previous, current, 0}
        end
        current = redis.call('INCR', KEYS[2])
        if current == 1 then
            redis.call('PEXPIRE', KEYS[2], ARGV[5])
        end
        return {previous, current, 1}
        LUA;

    public function __construct(
        private RedisScripts $redis,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function hit(string $consumer, Limit $limit): LimitState
    {
        return $this->count('hit', $consumer, $limit);
    }

    public function refund(string $consumer, Limit $limit): LimitState
    {
        return $this->count('refund', $consumer, $limit);
    }

    private function count(string $mode, string $consumer, Limit $limit): LimitState
    {
        $window = SlidingWindow::at($this->clock?->now() ?? new \DateTimeImmutable(), $limit->window);
        // The hash tag keeps both windows of a counter on one Redis Cluster slot, as a script requires.
        $key = 'tollbooth_rl:{'.hash('xxh128', $consumer.'|'.$limit->scope.'|'.$limit->name.'|'.$limit->window).'}:';

        try {
            $result = $this->redis->eval(
                self::SCRIPT,
                [$key.($window->start - $limit->window), $key.$window->start],
                [$mode, $limit->limit, $window->size, $window->elapsed, $window->ttl()],
            );
            if (!\is_array($result) || 3 !== \count($result)) {
                throw new \UnexpectedValueException(\sprintf('The rate limit script returned %s.', get_debug_type($result)));
            }
            [$previous, $current, $accepted] = array_map(static fn (mixed $value): int => is_numeric($value) ? (int) $value : 0, array_values($result));
        } catch (\Throwable $exception) {
            // Like a cache pool that cannot be reached, Redis being down lets calls through rather than refusing them all.
            $this->logger?->error('Tollbooth could not count rate limit "{limit}" on Redis: {message}', ['limit' => $limit->name, 'message' => $exception->getMessage(), 'exception' => $exception]);

            return $window->state($limit, 0, 0, true);
        }

        return $window->state($limit, $previous, $current, 1 === $accepted);
    }
}
