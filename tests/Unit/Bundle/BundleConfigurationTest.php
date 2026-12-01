<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Bundle;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Tollbooth\Auth\ApiKey\InMemoryApiKeyProvider;
use Tollbooth\Auth\ApiKey\ManageableApiKeyProviderInterface;
use Tollbooth\Auth\DependencyInjection\ManageableKeyProviderPass;
use Tollbooth\RateLimit\CounterInterface;
use Tollbooth\RateLimit\FixedWindowCounter;
use Tollbooth\RateLimit\Health\CounterStorageCheck;
use Tollbooth\RateLimit\Health\RedisCounterStorageCheck;
use Tollbooth\RateLimit\Redis\RedisScripts;
use Tollbooth\RateLimit\Redis\SlidingWindowCounter;
use Tollbooth\Tests\Fixtures\Auth\ManagedKeys;
use Tollbooth\TollboothBundle;

final class BundleConfigurationTest extends TestCase
{
    public function testAnUnreadableKeyExpiryIsRefusedAtBuildTime(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"next spring" is not a date.');

        $this->load(['auth' => ['api_keys' => ['acme' => ['id' => 'acme00000001', 'hash' => 'h', 'api' => 'default', 'expires_at' => 'next spring']]]]);
    }

    public function testAKeyMustNameTheOneApiItOpens(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"api"');

        $this->load(['auth' => ['api_keys' => ['acme' => ['id' => 'acme00000001', 'hash' => 'h']]]]);
    }

    public function testAKeyCannotOpenAnApiNoGroupDeclares(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The API key "acme" gives access to the API "shop", which no group declares. Give it one of: default, wholesale.');

        $this->load(['groups' => ['wholesale' => ['prefix' => '/wholesale']], 'auth' => ['api_keys' => ['acme' => ['id' => 'acme00000001', 'hash' => 'h', 'api' => 'shop']]]]);
    }

    public function testAnEmptyListOfAuthenticationMethodsIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('lists no method');

        $this->load(['groups' => ['partner' => ['prefix' => '/partner', 'auth' => []]]]);
    }

    public function testACustomKeyProviderCannotBeCombinedWithStoredKeys(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('cannot be combined with tollbooth.auth.doctrine_keys');

        $this->load(['auth' => ['api_key_provider' => 'app.keys', 'doctrine_keys' => ['enabled' => true]]]);
    }

    public function testACustomProviderThatCanSaveKeysManagesThem(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(ManageableKeyProviderPass::PROVIDER_PARAMETER, 'app.keys');
        $container->setDefinition('app.keys', new Definition(ManagedKeys::class));
        (new ManageableKeyProviderPass())->process($container);
        self::assertSame('app.keys', (string) $container->getAlias(ManageableApiKeyProviderInterface::class));

        $readOnly = new ContainerBuilder();
        $readOnly->setParameter(ManageableKeyProviderPass::PROVIDER_PARAMETER, 'app.keys');
        $readOnly->setDefinition('app.keys', new Definition(InMemoryApiKeyProvider::class));
        (new ManageableKeyProviderPass())->process($readOnly);
        self::assertFalse($readOnly->hasAlias(ManageableApiKeyProviderInterface::class));
    }

    public function testRateLimitsAreCountedOnTheCachePoolByDefault(): void
    {
        $container = $this->load(['rate_limit' => ['plans' => ['free' => ['60/minute']]]]);

        self::assertSame(FixedWindowCounter::class, (string) $container->getAlias(CounterInterface::class));
        self::assertTrue($container->hasDefinition(CounterStorageCheck::class));
        self::assertFalse($container->hasDefinition(RedisScripts::class));
    }

    public function testARedisDsnCountsOnRedis(): void
    {
        $container = $this->load(['rate_limit' => ['plans' => ['free' => ['60/minute']], 'redis' => 'redis://redis:6379']]);

        self::assertSame(SlidingWindowCounter::class, (string) $container->getAlias(CounterInterface::class));
        self::assertSame(['redis://redis:6379'], $container->getDefinition(RedisScripts::class)->getArguments());
        self::assertTrue($container->hasDefinition(RedisCounterStorageCheck::class));
        self::assertFalse($container->hasDefinition(CounterStorageCheck::class));
    }

    public function testARedisClientServiceCountsOnRedis(): void
    {
        $container = $this->load(['rate_limit' => ['redis' => ['client' => 'app.redis']]]);

        self::assertSame(SlidingWindowCounter::class, (string) $container->getAlias(CounterInterface::class));
        self::assertEquals([new Reference('app.redis')], $container->getDefinition(RedisScripts::class)->getArguments());
    }

    public function testARedisDsnAndClientCannotBeCombined(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('either a "dsn" or a "client", not both');

        $this->load(['rate_limit' => ['redis' => ['dsn' => 'redis://redis:6379', 'client' => 'app.redis']]]);
    }

    public function testAWebhookDeduplicatedByEventIdNeedsOne(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('needs an event_id');

        $this->load(['inbound' => ['enabled' => true, 'sources' => ['hubspot' => ['channel' => 'webhook', 'path' => '/hooks/hubspot', 'handler' => 'App\\Handler', 'deduplicate' => ['by' => 'external_id']]]]]);
    }

    public function testDeduplicationWindowsAndHoldsAreDurations(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('are durations');

        $this->load(['inbound' => ['enabled' => true, 'sources' => ['hubspot' => ['channel' => 'webhook', 'path' => '/hooks/hubspot', 'handler' => 'App\\Handler', 'max_hold' => 'a while']]]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach (['kernel.debug' => false, 'kernel.environment' => 'test', 'kernel.project_dir' => sys_get_temp_dir(), 'kernel.build_dir' => sys_get_temp_dir(), 'kernel.secret' => 's', 'kernel.bundles' => [], 'kernel.bundles_metadata' => []] as $name => $value) {
            $container->setParameter($name, $value);
        }
        $extension = (new TollboothBundle())->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container;
    }
}
