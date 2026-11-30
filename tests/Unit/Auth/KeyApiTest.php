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
use Tollbooth\Auth\Health\ApiKeyApiCheck;
use Tollbooth\Auth\Health\ApiKeyFindings;
use Tollbooth\Auth\TokenConsumerResolver;
use Tollbooth\Core\Health\HealthStatus;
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
        $fine = new ApiKey('fine00000001', 'web-shop', 'h', api: 'shop');
        $none = new ApiKey('nokey0000001', 'legacy', 'h');
        $gone = new ApiKey('gone00000001', 'old-partner', 'h', api: 'v1');
        $apis = ['default', 'shop'];

        $result = (new ApiKeyApiCheck($this->keys($fine, $none, $gone), $apis))->check();
        self::assertSame(HealthStatus::Critical, $result->status, 'a key that opens no API cuts its consumer off');
        self::assertSame('legacy gives access to no API, so every call with it is refused: give each one an API on its consumer page.', $result->summary);

        $result = (new ApiKeyApiCheck($this->keys($fine, $gone), $apis))->check();
        self::assertSame(HealthStatus::Critical, $result->status);
        self::assertSame('api_key_api.gone', $result->messageKey);

        $result = (new ApiKeyApiCheck($this->keys($fine), $apis))->check();
        self::assertSame(HealthStatus::Ok, $result->status);
        self::assertSame([], [...(new ApiKeyFindings($this->keys($none)))->findings()], 'no more a finding: a finding is never critical');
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
