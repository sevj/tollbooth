<?php

declare(strict_types=1);

namespace Tollbooth\Core\Routing;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tollbooth\Core\DependencyInjection\EndpointPass;
use Tollbooth\Core\Metadata\EndpointRegistry;

/**
 * @internal
 */
final class EndpointRouteLoader extends Loader
{
    public const string TYPE = 'tollbooth';
    public const string ENDPOINT_ATTRIBUTE = '_tollbooth_endpoint';
    public const string STATUS_ATTRIBUTE = '_tollbooth_status';
    public const string GROUP_ATTRIBUTE = '_tollbooth_group';
    public const string ENVELOPE_ATTRIBUTE = '_tollbooth_envelope';
    public const string CASE_ATTRIBUTE = '_tollbooth_case';
    public const string AUTH_ATTRIBUTE = '_tollbooth_auth';
    public const string SCOPES_ATTRIBUTE = '_tollbooth_scopes';
    public const string LIMITS_ATTRIBUTE = '_tollbooth_limits';
    public const string DEPRECATION_ATTRIBUTE = '_tollbooth_deprecation';

    /**
     * Where a route belongs, as every Switchyard product declares it (switchyard docs/design/suite.md).
     */
    public const string ZONE = '_zone';
    public const string SUBZONE = '_subzone';

    private bool $loaded = false;

    /**
     * @param iterable<RouteProviderInterface> $providers
     */
    public function __construct(
        private readonly EndpointRegistry $registry,
        private readonly string $pathPrefix,
        private readonly string $endpointsHash,
        ?string $env = null,
        private readonly iterable $providers = [],
    ) {
        parent::__construct($env);
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if ($this->loaded) {
            throw new \RuntimeException('The "tollbooth" routes are already imported. Import them only once.');
        }
        $this->loaded = true;

        $prefix = '/' === $this->pathPrefix ? '' : rtrim($this->pathPrefix, '/');
        $collection = new RouteCollection();
        foreach ($this->registry->all() as $endpoint) {
            $collection->add($endpoint->routeName(), new Route(
                path: $prefix.$endpoint->path,
                defaults: [
                    '_controller' => $endpoint->serviceId,
                    self::ENDPOINT_ATTRIBUTE => $endpoint->name,
                    self::STATUS_ATTRIBUTE => $endpoint->status,
                    self::GROUP_ATTRIBUTE => $endpoint->group,
                    self::ENVELOPE_ATTRIBUTE => $endpoint->envelope,
                    self::CASE_ATTRIBUTE => $endpoint->case,
                    self::AUTH_ATTRIBUTE => $endpoint->auth,
                    self::SCOPES_ATTRIBUTE => $endpoint->scopes,
                    self::LIMITS_ATTRIBUTE => $endpoint->limits,
                    self::DEPRECATION_ATTRIBUTE => $endpoint->deprecation,
                    // The suite's route zones: the application's API, one subzone per group of endpoints.
                    self::ZONE => 'API',
                    self::SUBZONE => $endpoint->group,
                ],
                requirements: $endpoint->requirements,
                methods: [$endpoint->method],
            ));
            $collection->addResource(new FileResource($endpoint->file));
        }
        $collection->addResource(new ContainerParametersResource([EndpointPass::HASH_PARAMETER => $this->endpointsHash]));
        foreach ($this->providers as $provider) {
            $routes = $provider->routes();
            foreach (array_keys($routes->all()) as $name) {
                $endpoint = $collection->get($name)?->getDefault(self::ENDPOINT_ATTRIBUTE);
                if (\is_string($endpoint)) {
                    throw new \LogicException(\sprintf('The route name "%s" of the endpoint "%s" is taken by one of Tollbooth\'s own pages. Rename the endpoint with #[Endpoint(name: ...)].', $name, $endpoint));
                }
            }
            // Tollbooth's own pages sit in the suite's zone, unless the provider said otherwise.
            foreach ($routes->all() as $route) {
                if (!$route->hasDefault(self::ZONE)) {
                    $route->addDefaults([self::ZONE => 'Switchyard', self::SUBZONE => 'Tollbooth']);
                }
            }
            $collection->addCollection($routes);
        }

        return $collection;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return self::TYPE === $type;
    }
}
