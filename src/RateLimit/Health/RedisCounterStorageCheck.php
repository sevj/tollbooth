<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit\Health;

use Tollbooth\Core\Health\CheckResult;
use Tollbooth\Core\Health\HealthCheckInterface;
use Tollbooth\RateLimit\Redis\RedisScripts;

/**
 * @internal
 */
final readonly class RedisCounterStorageCheck implements HealthCheckInterface
{
    public function __construct(
        private RedisScripts $redis,
    ) {
    }

    public function name(): string
    {
        return 'rate_limit_storage';
    }

    public function check(): CheckResult
    {
        $token = bin2hex(random_bytes(8));
        $start = microtime(true);
        try {
            // A script rather than PING: the counters need scripting, which some managed Redis offers restrict.
            $read = $this->redis->eval('return ARGV[1]', [], [$token]);
        } catch (\Throwable $exception) {
            return CheckResult::critical(\sprintf('Redis does not run the rate limit script (%s): calls are let through without being counted.', $exception->getMessage()), 'rate_limit_storage.redis_down', ['%error%' => $exception->getMessage()]);
        }
        $elapsed = (microtime(true) - $start) * 1000;

        if ($read !== $token) {
            return CheckResult::critical('Redis does not run the rate limit script (unexpected answer): calls are let through without being counted.', 'rate_limit_storage.redis_down', ['%error%' => 'unexpected answer']);
        }

        return CheckResult::ok(\sprintf('Redis answers in %.1f ms.', $elapsed), 'rate_limit_storage.redis_ok', ['%ms%' => \sprintf('%.1f', $elapsed)]);
    }
}
