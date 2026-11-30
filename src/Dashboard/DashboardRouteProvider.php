<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard;

use Switchyard\Ui\Asset\AssetRoutes;
use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tollbooth\Core\Routing\RouteProviderInterface;
use Tollbooth\Dashboard\Controller\ApisController;
use Tollbooth\Dashboard\Controller\ChangesController;
use Tollbooth\Dashboard\Controller\ConfigurationController;
use Tollbooth\Dashboard\Controller\ConsumersController;
use Tollbooth\Dashboard\Controller\EndpointController;
use Tollbooth\Dashboard\Controller\EndpointListController;
use Tollbooth\Dashboard\Controller\HealthController;
use Tollbooth\Dashboard\Controller\HomeController;
use Tollbooth\Dashboard\Controller\InboundController;
use Tollbooth\Dashboard\Controller\KeysController;
use Tollbooth\Dashboard\Controller\LegacyRedirectController;
use Tollbooth\Dashboard\Controller\MapController;
use Tollbooth\Dashboard\Controller\ModelsController;
use Tollbooth\Dashboard\Controller\RequestsController;

/**
 * @internal
 */
final readonly class DashboardRouteProvider implements RouteProviderInterface
{
    public const string PREFIX = 'tollbooth_dashboard';
    public const string HOME = 'tollbooth_dashboard';
    public const string APIS = 'tollbooth_dashboard_apis';
    public const string API_CONFIGURATION = 'tollbooth_dashboard_api_configuration';
    public const string MAP = 'tollbooth_dashboard_map';
    public const string MAP_MERMAID = 'tollbooth_dashboard_map_mermaid';
    public const string ENDPOINTS = 'tollbooth_dashboard_endpoints';
    public const string ENDPOINT = 'tollbooth_dashboard_endpoint';
    public const string MODELS = 'tollbooth_dashboard_models';
    public const string MODEL = 'tollbooth_dashboard_model';
    public const string MODEL_SVG = 'tollbooth_dashboard_model_svg';
    public const string REQUESTS = 'tollbooth_dashboard_requests';
    public const string REQUESTS_FEED = 'tollbooth_dashboard_requests_feed';
    public const string REQUESTS_EXPORT = 'tollbooth_dashboard_requests_export';
    public const string CONSUMERS = 'tollbooth_dashboard_consumers';
    public const string CONSUMER = 'tollbooth_dashboard_consumer';
    public const string KEY_NEW = 'tollbooth_dashboard_key_new';
    public const string KEY_ROTATE = 'tollbooth_dashboard_key_rotate';
    public const string KEY_PLAN = 'tollbooth_dashboard_key_plan';
    public const string KEY_API = 'tollbooth_dashboard_key_api';
    public const string KEY_REVOKE = 'tollbooth_dashboard_key_revoke';
    public const string CHANGES = 'tollbooth_dashboard_changes';
    public const string HEALTH = 'tollbooth_dashboard_health';
    public const string CONFIGURATION = 'tollbooth_dashboard_configuration';
    public const string PLAN_NEW = 'tollbooth_dashboard_plan_new';
    public const string PLAN_EDIT = 'tollbooth_dashboard_plan_edit';
    public const string PLAN_DELETE = 'tollbooth_dashboard_plan_delete';
    public const string INBOUND = 'tollbooth_dashboard_inbound';
    public const string INBOUND_SOURCE = 'tollbooth_dashboard_inbound_source';
    public const string INBOUND_POLL = 'tollbooth_dashboard_inbound_poll';
    public const string INBOUND_RECEPTIONS = 'tollbooth_dashboard_inbound_receptions';
    public const string INBOUND_RECEPTION = 'tollbooth_dashboard_inbound_reception';
    public const string INBOUND_CONTENT = 'tollbooth_dashboard_inbound_content';
    public const string INBOUND_REPLAY = 'tollbooth_dashboard_inbound_replay';
    public const string LEGACY = 'tollbooth_dashboard_legacy_';
    public const string LEGACY_PATH = '/_tollbooth';
    public const string DEFAULT_PATH = '/switchyard/tollbooth';
    /**
     * The API list and the screens of one API, under {path}/apis.
     */
    public const array API_SCREENS = [self::APIS, self::MAP, self::ENDPOINTS, self::ENDPOINT, self::MODELS, self::MODEL, self::REQUESTS, self::CHANGES, self::API_CONFIGURATION];
    private const string LEGACY_SCREENS = 'map|endpoints|models|requests|consumers|changes|status|health|configuration|inbound';

    public function __construct(
        private string $path = self::DEFAULT_PATH,
        private bool $monitoring = true,
        private bool $models = true,
        private bool $changes = true,
        private bool $health = true,
        private bool $inbound = false,
    ) {
    }

    public function routes(): RouteCollection
    {
        $base = rtrim($this->path, '/');
        $group = ['group' => '[A-Za-z0-9_.-]+'];

        $routes = new RouteCollection();
        AssetRoutes::add($routes, $base);
        $routes->add(self::HOME, new Route('' === $base ? '/' : $base, ['_controller' => HomeController::class], methods: ['GET']));
        $routes->add(self::APIS, new Route($base.'/apis', ['_controller' => ApisController::class], methods: ['GET']));
        $api = $base.'/apis/{group}';
        $routes->add(self::MAP_MERMAID, new Route($api.'/map.mmd', ['_controller' => MapController::class.'::mermaid'], $group, methods: ['GET']));
        $routes->add(self::MAP, new Route($api.'/map', ['_controller' => MapController::class.'::page'], $group, methods: ['GET']));
        $routes->add(self::ENDPOINTS, new Route($api.'/endpoints', ['_controller' => EndpointListController::class], $group, methods: ['GET']));
        $routes->add(self::ENDPOINT, new Route($api.'/endpoints/{name}', ['_controller' => EndpointController::class], [...$group, 'name' => '[A-Za-z0-9_.-]+'], methods: ['GET']));
        $routes->add(self::MODELS, new Route($api.'/models', ['_controller' => ModelsController::class.'::index'], $group, methods: ['GET']));
        $routes->add(self::MODEL_SVG, new Route($api.'/models/{model}.svg', ['_controller' => ModelsController::class.'::svg'], [...$group, 'model' => '[A-Za-z0-9_]+'], methods: ['GET']));
        $routes->add(self::MODEL, new Route($api.'/models/{model}', ['_controller' => ModelsController::class.'::page'], [...$group, 'model' => '[A-Za-z0-9_]+'], methods: ['GET']));
        $routes->add(self::REQUESTS_EXPORT, new Route($api.'/requests.ndjson', ['_controller' => RequestsController::class.'::export'], $group, methods: ['GET']));
        $routes->add(self::REQUESTS_FEED, new Route($api.'/requests/feed', ['_controller' => RequestsController::class.'::feed'], $group, methods: ['GET']));
        $routes->add(self::REQUESTS, new Route($api.'/requests', ['_controller' => RequestsController::class.'::page'], $group, methods: ['GET']));
        $routes->add(self::CHANGES, new Route($api.'/changes', ['_controller' => ChangesController::class], $group, methods: ['GET']));
        $routes->add(self::API_CONFIGURATION, new Route($api.'/configuration', ['_controller' => ConfigurationController::class.'::api'], $group, methods: ['GET']));
        $routes->add(self::CONSUMERS, new Route($base.'/consumers', ['_controller' => ConsumersController::class.'::list'], methods: ['GET']));
        $routes->add(self::KEY_NEW, new Route($base.'/consumers/keys/new', ['_controller' => KeysController::class.'::create'], methods: ['GET', 'POST']));
        foreach (['rotate' => self::KEY_ROTATE, 'plan' => self::KEY_PLAN, 'api' => self::KEY_API, 'revoke' => self::KEY_REVOKE] as $action => $name) {
            $routes->add($name, new Route($base.'/consumers/{consumer}/'.$action, ['_controller' => KeysController::class.'::'.$action], ['consumer' => '[^/]+'], methods: ['POST']));
        }
        $routes->add(self::CONSUMER, new Route($base.'/consumers/{consumer}', ['_controller' => ConsumersController::class.'::page'], ['consumer' => '[^/]+'], methods: ['GET']));
        $routes->add(self::HEALTH, new Route($base.'/health', ['_controller' => HealthController::class], methods: ['GET']));
        $routes->add(self::CONFIGURATION, new Route($base.'/configuration', ['_controller' => ConfigurationController::class.'::page'], methods: ['GET']));
        $routes->add(self::PLAN_NEW, new Route($base.'/configuration/plans/new', ['_controller' => ConfigurationController::class.'::create'], methods: ['GET', 'POST']));
        $routes->add(self::PLAN_DELETE, new Route($base.'/configuration/plans/{plan}/delete', ['_controller' => ConfigurationController::class.'::delete'], ['plan' => '[a-z0-9][a-z0-9_-]*'], methods: ['POST']));
        $routes->add(self::PLAN_EDIT, new Route($base.'/configuration/plans/{plan}', ['_controller' => ConfigurationController::class.'::edit'], ['plan' => '[a-z0-9][a-z0-9_-]*'], methods: ['GET', 'POST']));
        if ($this->inbound) {
            $source = ['source' => '[a-z][a-z0-9_-]*'];
            $reception = ['id' => '[0-9a-f]{26}'];
            $routes->add(self::INBOUND, new Route($base.'/inbound', ['_controller' => InboundController::class.'::sources'], methods: ['GET']));
            $routes->add(self::INBOUND_RECEPTIONS, new Route($base.'/inbound/receptions', ['_controller' => InboundController::class.'::receptions'], methods: ['GET']));
            $routes->add(self::INBOUND_CONTENT, new Route($base.'/inbound/receptions/{id}/content', ['_controller' => InboundController::class.'::content'], $reception, methods: ['GET']));
            $routes->add(self::INBOUND_REPLAY, new Route($base.'/inbound/receptions/{id}/replay', ['_controller' => InboundController::class.'::replay'], $reception, methods: ['POST']));
            $routes->add(self::INBOUND_RECEPTION, new Route($base.'/inbound/receptions/{id}', ['_controller' => InboundController::class.'::reception'], $reception, methods: ['GET']));
            $routes->add(self::INBOUND_POLL, new Route($base.'/inbound/sources/{source}/poll', ['_controller' => InboundController::class.'::poll'], $source, methods: ['POST']));
            $routes->add(self::INBOUND_SOURCE, new Route($base.'/inbound/sources/{source}', ['_controller' => InboundController::class.'::source'], $source, methods: ['GET']));
        }
        // Up to 0.32 every screen sat under the API picked in the side selector: {base}/{group}/{screen}.
        $routes->add(self::LEGACY.'group', new Route(
            $base.'/{group}/{screen}{rest}',
            ['_controller' => LegacyRedirectController::class, 'rest' => ''],
            [...$group, 'screen' => self::LEGACY_SCREENS, 'rest' => '(/[^.]*)?'],
            methods: ['GET'],
        ));
        foreach ($this->legacyBases($base) as $index => $legacy) {
            $routes->add(self::LEGACY.$index, new Route(
                $legacy.'/{screen}/{group}{rest}',
                ['_controller' => LegacyRedirectController::class, 'rest' => ''],
                ['screen' => self::LEGACY_SCREENS, 'group' => '[A-Za-z0-9_-]+', 'rest' => '(/[^.]*)?'],
                methods: ['GET'],
            ));
        }
        if (self::LEGACY_PATH !== $base) {
            $routes->add(self::LEGACY.'home', new Route(self::LEGACY_PATH, ['_controller' => RedirectController::class.'::urlRedirectAction', 'path' => '' === $base ? '/' : $base, 'permanent' => true], methods: ['GET']));
        }

        $routes->remove(array_merge(
            $this->monitoring ? [] : [self::REQUESTS, self::REQUESTS_FEED, self::REQUESTS_EXPORT],
            $this->models ? [] : [self::MODELS, self::MODEL, self::MODEL_SVG],
            $this->changes ? [] : [self::CHANGES],
            $this->health ? [] : [self::HEALTH],
        ));

        return $routes;
    }

    /**
     * @return list<string>
     */
    private function legacyBases(string $base): array
    {
        return array_values(array_unique([$base, self::LEGACY_PATH]));
    }
}
