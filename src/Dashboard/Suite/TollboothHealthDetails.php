<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Kit\Health\HealthFact;
use Switchyard\Kit\Health\HealthProbe;
use Switchyard\Kit\Health\ProductHealthDetailsProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Inbound\InboundBoard;
use Tollbooth\Health\HealthRunner;

/**
 * What Tollbooth's block of the suite's general page shows next to its checks: how many APIs and inbound
 * sources, its own facts (conventions, rate limits, monitoring, APIs), and the probes for an orchestrator.
 * Its version, PHP, Symfony and the environment are shared by every product and shown in the suite's block.
 *
 * @internal
 */
final readonly class TollboothHealthDetails implements ProductHealthDetailsProviderInterface
{
    private const array SHARED = ['tollbooth', 'symfony', 'php', 'environment'];

    public function __construct(
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?HealthRunner $runner = null,
        private ?InboundBoard $inbound = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function headline(): array
    {
        $headline = [$this->trans('dashboard.health.headline.apis', ['%count%' => \count($this->groups->names())])];
        if (null !== $this->inbound) {
            $headline[] = $this->trans('dashboard.health.headline.sources', ['%count%' => \count($this->inbound->names())]);
        }

        return $headline;
    }

    public function facts(): array
    {
        $facts = [];
        foreach ($this->runner?->facts() ?? [] as $name => $value) {
            if (\in_array($name, self::SHARED, true)) {
                continue;
            }
            $facts[] = new HealthFact(str_replace('_', ' ', $name), $value);
        }
        foreach ($this->groups->names() as $group) {
            $facts[] = new HealthFact('api '.$group, $this->trans('dashboard.map.count.endpoints', ['%count%' => \count($this->groups->endpoints($group))]));
        }

        return $facts;
    }

    public function probes(): array
    {
        $probes = [];
        foreach (['tollbooth_health_live' => 'live', 'tollbooth_health_ready' => 'ready', 'tollbooth_health' => 'report'] as $route => $meaning) {
            try {
                $probes[] = new HealthProbe('GET', $this->urls->generate($route), $this->trans('dashboard.health.probe.'.$meaning));
            } catch (\Throwable) {
                // The probes are off with tollbooth.health.
            }
        }

        return $probes;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'tollbooth');
    }
}
