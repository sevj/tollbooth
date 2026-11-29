<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Kit\Navigation\NavigationProviderInterface;
use Switchyard\Kit\Navigation\NavItem;
use Switchyard\Kit\Navigation\NavSection;
use Switchyard\Kit\Navigation\Tone;
use Symfony\Component\HttpFoundation\RequestStack;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\Inbound\InboundBoard;
use Tollbooth\Dashboard\Shell;

/**
 * @internal
 */
final readonly class TollboothNavigation implements NavigationProviderInterface
{
    private const string ICON = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true">%s</svg>';

    private const array ICONS = [
        'map' => '<rect x="1.5" y="1.5" width="5" height="5"></rect><rect x="9.5" y="1.5" width="5" height="5"></rect><rect x="1.5" y="9.5" width="5" height="5"></rect><path d="M6.5 4h3M4 6.5v3"></path>',
        'endpoints' => '<path d="M1.5 3h2M6 3h8.5M1.5 8h2M6 8h8.5M1.5 13h2M6 13h8.5"></path>',
        'models' => '<rect x="1.5" y="2" width="13" height="12"></rect><path d="M1.5 6h13M6 6v8"></path>',
        'requests' => '<path d="M1.5 5h11M10 2.5 12.5 5 10 7.5M14.5 11h-11M6 8.5 3.5 11 6 13.5"></path>',
        'consumers' => '<path d="M2 14v-1.5A3.5 3.5 0 0 1 5.5 9h1A3.5 3.5 0 0 1 10 12.5V14M6 7a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM11 2.2a2.5 2.5 0 0 1 0 4.6M12.5 9.2A3.5 3.5 0 0 1 14.5 12.5V14"></path>',
        'changes' => '<circle cx="4" cy="3.5" r="1.8"></circle><circle cx="12" cy="12.5" r="1.8"></circle><path d="M4 5.3V14.5M12 10.7V6.5a2 2 0 0 0-2-2H7M8.5 3 7 4.5 8.5 6"></path>',
        'health' => '<path d="M1.5 8.5h3l1.5-4 3 7.5 1.5-3.5h4"></path>',
        'configuration' => '<path d="M2 4.5h7M12 4.5h2M2 11.5h2M7 11.5h7"></path><circle cx="10.5" cy="4.5" r="1.5"></circle><circle cx="5.5" cy="11.5" r="1.5"></circle>',
        'openapi' => '<path d="M5 4 1.5 8 5 12M11 4l3.5 4-3.5 4M9.5 2.5l-3 11"></path>',
        'inbound' => '<path d="M1.5 9.5v4h13v-4M8 1.5v8M4.5 6 8 9.5 11.5 6"></path>',
    ];

    public function __construct(private Shell $shell, private RequestStack $requests, private ?InboundBoard $inbound = null)
    {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function sections(): array
    {
        $parameters = $this->requests->getCurrentRequest()?->attributes->get('_route_params');
        $group = \is_array($parameters) ? ($parameters['group'] ?? null) : null;
        $group = \is_string($group) && $this->shell->has($group) ? $group : $this->shell->firstGroup();
        if (null === $group) {
            return [];
        }

        $menu = $this->shell->menu($group);
        $on = ['group' => $group];
        $item = static fn (string $name, string $route, array $routes, ?int $counter = null, ?Tone $tone = null, bool $visible = true): NavItem => new NavItem(
            'dashboard.nav.'.$name,
            $route,
            $on,
            icon: \sprintf(self::ICON, self::ICONS[$name]),
            domain: 'tollbooth',
            active: static fn (string $current): bool => \in_array($current, $routes, true),
            counter: $counter,
            counterTone: $tone,
            visible: $visible,
        );

        return [
            new NavSection([
                $item('map', Routes::MAP, [Routes::MAP]),
                $item('endpoints', Routes::ENDPOINTS, [Routes::ENDPOINTS, Routes::ENDPOINT], $menu['endpoints']),
                $item('models', Routes::MODELS, [Routes::MODELS, Routes::MODEL], $menu['models'], visible: null !== $menu['models']),
                $item('requests', Routes::REQUESTS, [Routes::REQUESTS], visible: $menu['requests']),
                $item('consumers', Routes::CONSUMERS, [Routes::CONSUMERS, Routes::CONSUMER, Routes::KEY_NEW, Routes::KEY_ROTATE, Routes::KEY_PLAN, Routes::KEY_REVOKE]),
                $item('changes', Routes::CHANGES, [Routes::CHANGES], ($menu['changes'] ?? 0) > 0 ? $menu['changes'] : null, Tone::Bad, null !== $menu['changes']),
                ...(null === $this->inbound ? [] : [$item('inbound', Routes::INBOUND, [Routes::INBOUND, Routes::INBOUND_SOURCE, Routes::INBOUND_POLL, Routes::INBOUND_RECEPTIONS, Routes::INBOUND_RECEPTION, Routes::INBOUND_REPLAY], ($problems = $this->problems()) > 0 ? $problems : null, Tone::Bad)]),
            ]),
            new NavSection([
                $item('health', Routes::HEALTH, [Routes::HEALTH], visible: $menu['health']),
                $item('configuration', Routes::CONFIGURATION, [Routes::CONFIGURATION, Routes::PLAN_NEW, Routes::PLAN_EDIT, Routes::PLAN_DELETE]),
                ...(null === $menu['docs'] ? [] : [$item('openapi', $menu['docs'], [])]),
            ]),
        ];
    }

    private function problems(): int
    {
        try {
            return $this->inbound?->problems() ?? 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
