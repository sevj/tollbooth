<?php

declare(strict_types=1);

namespace Tollbooth\RateLimit\Redis;

use Predis\ClientInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Runs Lua scripts on the clients Symfony's RedisAdapter::createConnection() returns: phpredis \Redis or
 * \RedisCluster (Symfony's lazy proxies included), or Predis. An unsupported client fails when the service is built.
 *
 * @internal
 */
final readonly class RedisScripts
{
    private \Redis|\RedisCluster|ClientInterface $client;

    public function __construct(object $client)
    {
        if (!$client instanceof \Redis && !$client instanceof \RedisCluster && !$client instanceof ClientInterface) {
            throw new \InvalidArgumentException(\sprintf('Tollbooth counts rate limits on Redis with a \Redis or \RedisCluster client (ext-redis) or a Predis client, not with %s. A DSN listing several hosts needs "redis_cluster=1" (or Predis).', get_debug_type($client)));
        }
        $this->client = $client;
    }

    public static function connect(string $dsn): self
    {
        // Lazy: Redis being down must not break the requests that build the counter, only leave calls uncounted.
        return new self(RedisAdapter::createConnection($dsn, ['lazy' => true]));
    }

    /**
     * @param list<string>     $keys
     * @param list<int|string> $arguments
     */
    public function eval(string $script, array $keys, array $arguments): mixed
    {
        $client = $this->client;
        if ($client instanceof ClientInterface) {
            return $client->eval($script, \count($keys), ...$keys, ...array_map(static fn (int|string $argument): string => (string) $argument, $arguments));
        }

        $result = $client->eval($script, [...$keys, ...$arguments], \count($keys));
        if (false === $result && null !== $error = $client->getLastError()) {
            $client->clearLastError();

            throw new \RuntimeException($error);
        }

        return $result;
    }
}
