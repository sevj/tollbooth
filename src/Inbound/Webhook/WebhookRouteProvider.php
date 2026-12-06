<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Webhook;

use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tollbooth\Core\Routing\RouteProviderInterface;

/**
 * @internal
 */
final readonly class WebhookRouteProvider implements RouteProviderInterface
{
    public const string PATHS_PARAMETER = 'tollbooth.inbound.webhook_paths';

    /**
     * @param array<string, string> $paths webhook path per source
     */
    public function __construct(
        private array $paths,
    ) {
    }

    public function routes(): RouteCollection
    {
        $routes = new RouteCollection();
        foreach ($this->paths as $source => $path) {
            $routes->add('tollbooth_inbound_webhook_'.$source, new Route(
                '/'.ltrim($path, '/'),
                ['_controller' => WebhookController::class, '_tollbooth_source' => $source, '_zone' => 'API', '_subzone' => 'Webhooks'],
                methods: ['POST', 'PUT'],
            ));
        }
        $routes->addResource(new ContainerParametersResource([self::PATHS_PARAMETER => $this->paths]));

        return $routes;
    }
}
