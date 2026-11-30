<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Tollbooth\Tests\Fixtures\TestKeys;

/**
 * The HTTP contract with the counters on Redis, when TOLLBOOTH_TEST_REDIS_URL holds its DSN. The clock stands at
 * 14:02:05: five seconds into the current 10-second and 1-minute windows.
 */
final class RedisRateLimitTest extends FunctionalTestCase
{
    public function testEveryLimitIsReportedWithTheTimeUntilTheQuotaIsBack(): void
    {
        $client = $this->client();
        $this->call($client, '/api/things/7');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('RateLimit-Policy', '"burst";q=3;w=10, "minute";q=5;w=60');
        self::assertResponseHeaderSame('RateLimit', '"burst";r=2;t=15, "minute";r=4;t=115');
    }

    public function testARefusedCallIsToldWhenToRetryAndCountedNowhere(): void
    {
        $client = $this->client();
        for ($i = 0; $i < 3; ++$i) {
            $this->call($client, '/api/things/7');
            self::assertResponseStatusCodeSame(200);
        }

        $this->call($client, '/api/things/7');

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Retry-After', '6');
        self::assertResponseHeaderSame('RateLimit', '"burst";r=0;t=6, "minute";r=2;t=115');
        self::assertSame([
            ['name' => 'burst', 'limit' => 3, 'remaining' => 0, 'reset' => 6],
            ['name' => 'minute', 'limit' => 5, 'remaining' => 2, 'reset' => 115],
        ], $this->json($client)['limiters']);
    }

    private function client(): KernelBrowser
    {
        $url = getenv('TOLLBOOTH_TEST_REDIS_URL');
        if (!\is_string($url) || '' === $url) {
            self::markTestSkipped('Set TOLLBOOTH_TEST_REDIS_URL to run rate limiting on Redis.');
        }

        $redis = RedisAdapter::createConnection($url);
        self::assertInstanceOf(\Redis::class, $redis);
        $keys = $redis->keys('tollbooth_rl:*');
        if (\is_array($keys) && [] !== $keys) {
            $redis->del($keys);
        }

        return self::createClient(['environment' => 'rate_limit_redis']);
    }

    private function call(KernelBrowser $client, string $path): void
    {
        $client->request('GET', $path, server: ['HTTP_X_API_KEY' => TestKeys::READER]);
    }
}
