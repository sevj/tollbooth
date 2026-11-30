<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tollbooth\Auth\AccessListener;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ApiKeyAuthenticator;
use Tollbooth\Auth\ApiKey\ApiKeyFormat;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Auth\Consumer;
use Tollbooth\Auth\Health\ApiKeyFindings;
use Tollbooth\Auth\TokenConsumerResolver;
use Tollbooth\Core\Health\Finding;
use Tollbooth\Core\Routing\EndpointRouteLoader;

final class KeyApiTest extends TestCase
{
    private const string SECRET = 'SSSSSSSSSSSSSSSSSSSSSSSSSSSSSSSS';

    public function testAKeyOpensItsOwnApi(): void
    {
        $request = $this->call('shop', 'shop');

        $consumer = $request->attributes->get(AccessListener::CONSUMER_ATTRIBUTE);
        self::assertInstanceOf(Consumer::class, $consumer);
        self::assertSame('shop', $consumer->api);
    }

    public function testAKeyIsRefusedOnAnotherApiAndTheRefusalNamesBoth(): void
    {
        try {
            $this->call('wholesale', 'shop');
            self::fail('The key opened an API that is not its own.');
        } catch (AccessDeniedHttpException $refused) {
            self::assertSame('This key gives access to the API wholesale, not to shop.', $refused->getMessage());
        }
    }

    public function testAKeyWithoutApiIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('This key gives access to no API yet: give it one in Tollbooth.');

        $this->call(null, 'shop');
    }

    public function testHealthCallsAKeyWithoutApiOrWithAGoneOneCritical(): void
    {
        $findings = new ApiKeyFindings($this->keys(
            new ApiKey('nokey0000001', 'legacy', 'h'),
            new ApiKey('gone00000001', 'old-partner', 'h', api: 'v1'),
            new ApiKey('fine00000001', 'web-shop', 'h', api: 'shop'),
        ), apis: ['default', 'shop']);

        $messages = array_map(static fn (Finding $finding): string => ($finding->warning ? 'warning: ' : 'critical: ').$finding->message, [...$findings->findings()]);

        self::assertSame([
            'critical: The API key of "legacy" gives access to no API, so it is refused: give it one on its consumer page.',
            'critical: The API key of "old-partner" gives access to the API "v1", which no longer exists, so it is refused.',
        ], $messages);
    }

    private function call(?string $keyApi, string $group): Request
    {
        $request = new Request(server: ['HTTP_X_API_KEY' => 'tb_live_keyid0000001_'.self::SECRET]);
        $request->attributes->add([
            EndpointRouteLoader::ENDPOINT_ATTRIBUTE => true,
            EndpointRouteLoader::GROUP_ATTRIBUTE => $group,
            EndpointRouteLoader::AUTH_ATTRIBUTE => ['api_key'],
        ]);

        $listener = new AccessListener(
            new ApiKeyAuthenticator($this->keys(new ApiKey('keyid0000001', 'web-shop', ApiKeyFormat::hash(self::SECRET), api: $keyApi))),
            new TokenConsumerResolver(),
        );
        $listener(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    private function keys(ApiKey ...$keys): ListableApiKeyProviderInterface
    {
        return new class(array_values($keys)) implements ListableApiKeyProviderInterface {
            /**
             * @param list<ApiKey> $keys
             */
            public function __construct(private readonly array $keys)
            {
            }

            public function find(string $id): ?ApiKey
            {
                foreach ($this->keys as $key) {
                    if ($key->id === $id) {
                        return $key;
                    }
                }

                return null;
            }

            public function all(): iterable
            {
                return $this->keys;
            }
        };
    }
}
