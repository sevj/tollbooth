<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Tollbooth\Core\Health\HealthCheckInterface;
use Tollbooth\Dashboard\Changes\ContractChanges;
use Tollbooth\Dashboard\Models\ModelCatalogFactory;

/**
 * @internal
 */
final readonly class Shell
{
    public function __construct(
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private ?HealthCheckInterface $collector = null,
        private ?string $docsRoute = null,
        private ?ModelCatalogFactory $models = null,
        private bool $requests = false,
        private ?ContractChanges $changes = null,
        private bool $health = false,
        private ?CacheInterface $cache = null,
        private string $contractHash = '',
    ) {
    }

    private function modelCount(string $group): ?int
    {
        $models = $this->models;
        if (null === $models) {
            return null;
        }
        $count = static fn (): ?int => $models->catalog($group)?->count();
        if (null === $this->cache) {
            return $count();
        }

        $value = $this->cache->get('tollbooth_dashboard_models_'.hash('xxh128', $group.'|'.$this->contractHash), $count);

        return \is_int($value) ? $value : null;
    }

    /**
     * @return array{status: string, summary: string}|null
     */
    private function collector(): ?array
    {
        $collector = $this->collector;
        if (null === $collector) {
            return null;
        }
        $check = static function (?ItemInterface $item = null) use ($collector): array {
            $item?->expiresAfter(15);
            $result = $collector->check();

            return ['status' => $result->status->value, 'summary' => $result->summary];
        };
        if (null === $this->cache) {
            return $check();
        }

        return $this->cache->get('tollbooth_dashboard_collector', $check);
    }

    public function has(string $group): bool
    {
        return $this->groups->has($group);
    }

    public function apis(): int
    {
        return \count($this->groups->names());
    }

    public function health(): bool
    {
        return $this->health;
    }

    /**
     * Breaking contract changes across every API, for the counter of the APIs entry.
     */
    public function breaking(?string $group = null): int
    {
        if (null === $this->changes) {
            return 0;
        }
        $total = 0;
        foreach (null === $group ? $this->groups->names() : [$group] as $name) {
            $total += $this->changes->breaking($name);
        }

        return $total;
    }

    /**
     * @return array{endpoints: int, models: ?int, requests: bool, changes: ?int, health: bool, docs: ?string}
     */
    public function menu(string $group): array
    {
        return [
            'endpoints' => \count($this->groups->endpoints($group)),
            'models' => $this->modelCount($group),
            'requests' => $this->requests,
            'changes' => $this->changes?->breaking($group),
            'health' => $this->health,
            'docs' => $this->docsRoute,
        ];
    }

    /**
     * The page context of the shell. A screen of one API passes its group and gets the API's tabs; the screens
     * that belong to no API (consumers, inbound, health, configuration, the API list) pass null.
     *
     * @return array<string, mixed>
     */
    public function context(?string $group, string $screen): array
    {
        return [
            'shell' => [
                'screen' => $screen,
                'group' => $group,
                'mount' => null === $group ? null : $this->groups->mount($group),
                'tabs' => null === $group ? [] : $this->tabs($group, $screen),
                'apis' => array_map(fn (string $name): array => [
                    'name' => $name,
                    'mount' => $this->groups->mount($name),
                    'endpoints' => \count($this->groups->endpoints($name)),
                ], $this->groups->names()),
                'endpoints' => null === $group ? null : \count($this->groups->endpoints($group)),
                'models' => null === $group ? null : $this->modelCount($group),
                'collector' => $this->collector(),
            ],
        ];
    }

    /**
     * @return list<array{name: string, url: string, active: bool, counter: ?int, tone: ?string, external: bool}>
     */
    private function tabs(string $group, string $screen): array
    {
        $menu = $this->menu($group);
        $active = 'endpoint' === $screen ? 'endpoints' : $screen;
        $tab = fn (string $name, string $route, ?int $counter = null, ?string $tone = null): array => [
            'name' => $name,
            'url' => $this->urls->generate($route, ['group' => $group]),
            'active' => $name === $active,
            'counter' => $counter,
            'tone' => $tone,
            'external' => false,
        ];

        $tabs = [
            $tab('map', DashboardRouteProvider::MAP),
            $tab('endpoints', DashboardRouteProvider::ENDPOINTS, $menu['endpoints']),
        ];
        if (null !== $menu['models']) {
            $tabs[] = $tab('models', DashboardRouteProvider::MODELS, $menu['models']);
        }
        if ($menu['requests']) {
            $tabs[] = $tab('requests', DashboardRouteProvider::REQUESTS);
        }
        if (null !== $menu['changes']) {
            $tabs[] = $tab('changes', DashboardRouteProvider::CHANGES, $menu['changes'] > 0 ? $menu['changes'] : null, 'bad');
        }
        $tabs[] = $tab('settings', DashboardRouteProvider::API_CONFIGURATION);
        if (null !== $menu['docs']) {
            $tabs[] = [...$tab('docs', $menu['docs']), 'external' => true];
        }

        return $tabs;
    }
}
