<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\RateLimit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Clock\MockClock;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Core\Metadata\Limit;
use Tollbooth\RateLimit\Health\RedisCounterStorageCheck;
use Tollbooth\RateLimit\Redis\RedisScripts;
use Tollbooth\RateLimit\Redis\SlidingWindowCounter;

/**
 * Runs the Lua script on a real Redis when TOLLBOOTH_TEST_REDIS_URL holds its DSN (docker compose up -d redis).
 */
final class SlidingWindowCounterTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function clients(): iterable
    {
        yield 'phpredis' => ['phpredis'];
        yield 'predis' => ['predis'];
    }

    #[DataProvider('clients')]
    public function testHitsAreRefusedAtTheLimitAndRefundsGiveThemBack(string $client): void
    {
        $counter = new SlidingWindowCounter(self::redis($client), new MockClock('2026-11-30 10:00:10', 'UTC'));
        $limit = Limit::parse('3/minute', 'plan');
        $consumer = self::consumer();

        $first = $counter->hit($consumer, $limit);
        $second = $counter->hit($consumer, $limit);
        self::assertSame([true, 2, true, 1], [$first->accepted, $first->remaining, $second->accepted, $second->remaining]);
        $third = $counter->hit($consumer, $limit);
        $fourth = $counter->hit($consumer, $limit);
        self::assertSame([true, 0], [$third->accepted, $third->remaining]);
        self::assertSame([false, 0], [$fourth->accepted, $fourth->remaining]);

        $refund = $counter->refund($consumer, $limit);
        self::assertSame([true, 1], [$refund->accepted, $refund->remaining]);
        self::assertTrue($counter->hit($consumer, $limit)->accepted);
        self::assertFalse($counter->hit($consumer, $limit)->accepted);
    }

    #[DataProvider('clients')]
    public function testARefundNeverGoesBelowZero(string $client): void
    {
        $counter = new SlidingWindowCounter(self::redis($client), new MockClock('2026-11-30 10:00:10', 'UTC'));
        $limit = Limit::parse('3/minute', 'plan');
        $consumer = self::consumer();

        $refunds = [$counter->refund($consumer, $limit)->remaining, $counter->refund($consumer, $limit)->remaining];
        self::assertSame([3, 3, 2], [...$refunds, $counter->hit($consumer, $limit)->remaining]);
    }

    #[DataProvider('clients')]
    public function testTheWindowSlidesAcrossItsBoundary(string $client): void
    {
        $clock = new MockClock('2026-11-30 10:00:50', 'UTC');
        $counter = new SlidingWindowCounter(self::redis($client), $clock);
        $limit = Limit::parse('3/minute', 'plan');
        $consumer = self::consumer();

        foreach ([1, 2, 3] as $ignored) {
            self::assertTrue($counter->hit($consumer, $limit)->accepted);
        }

        // At 10:01:10 the three calls of the previous minute still weigh 2.5: one call passes, not three.
        $clock->sleep(20);
        self::assertTrue($counter->hit($consumer, $limit)->accepted);
        $refused = $counter->hit($consumer, $limit);
        self::assertSame([false, 0, 11], [$refused->accepted, $refused->remaining, $refused->resetIn]);

        $clock->sleep(10);
        self::assertFalse($counter->hit($consumer, $limit)->accepted);
        $clock->sleep(1);
        self::assertTrue($counter->hit($consumer, $limit)->accepted);
    }

    #[DataProvider('clients')]
    public function testCountersExpireOnTheirOwn(string $client): void
    {
        $url = self::url();
        $raw = 'predis' === $client ? new Client($url) : RedisAdapter::createConnection($url);
        $counter = new SlidingWindowCounter(new RedisScripts($raw), new MockClock('2026-11-30 10:00:15', 'UTC'));
        $consumer = self::consumer();
        $limit = Limit::parse('3/minute', 'plan');
        $counter->hit($consumer, $limit);

        $key = 'tollbooth_rl:{'.hash('xxh128', $consumer.'|plan|minute|60').'}:'.strtotime('2026-11-30 10:00:00 UTC');
        $ttl = $raw->pttl($key);
        self::assertIsInt($ttl);
        self::assertGreaterThan(100000, $ttl);
        self::assertLessThanOrEqual(106000, $ttl);
    }

    #[DataProvider('clients')]
    public function testTheHealthCheckRunsAScript(string $client): void
    {
        self::assertSame(HealthStatus::Ok, new RedisCounterStorageCheck(self::redis($client))->check()->status);
    }

    public function testCallsGoThroughUncountedWhenRedisCannotBeReached(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $redis = new RedisScripts(new Client('tcp://127.0.0.1:1', ['timeout' => 0.2]));
        $counter = new SlidingWindowCounter($redis, new MockClock('2026-11-30 10:00:15', 'UTC'), $logger);

        $state = $counter->hit('acme', Limit::parse('3/minute', 'plan'));

        self::assertSame([true, 3], [$state->accepted, $state->remaining]);
        self::assertCount(1, $logger->messages);
        self::assertSame(HealthStatus::Critical, new RedisCounterStorageCheck($redis)->check()->status);
    }

    public function testAnUnsupportedClientIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not with stdClass');

        new RedisScripts(new \stdClass());
    }

    private static function redis(string $client): RedisScripts
    {
        $url = self::url();

        return new RedisScripts('predis' === $client ? new Client($url) : RedisAdapter::createConnection($url));
    }

    private static function url(): string
    {
        $url = getenv('TOLLBOOTH_TEST_REDIS_URL');
        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('Set TOLLBOOTH_TEST_REDIS_URL to run the rate limit script on Redis.');
        }

        return $url;
    }

    private static function consumer(): string
    {
        return 'test-'.bin2hex(random_bytes(8));
    }
}
