<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Kit\Health\HealthCheck;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Health\HealthStatus as SuiteStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Health\HealthRunner;

/**
 * @internal
 */
final readonly class TollboothHealthProvider implements HealthCheckProviderInterface
{
    public function __construct(
        private HealthRunner $runner,
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function checks(): iterable
    {
        $group = $this->groups->names()[0] ?? null;
        $url = null === $group ? null : $this->urls->generate(DashboardRouteProvider::HEALTH, ['group' => $group]);

        foreach ($this->runner->run(false)->checks as $check) {
            yield new HealthCheck(
                $check->name,
                (str_starts_with($check->name, 'inbound.') ? $this->translated('dashboard.health.label.inbound', ['%source%' => substr($check->name, 8)]) : $this->translated('dashboard.health.label.'.$check->name)) ?? ucfirst(str_replace('_', ' ', $check->name)),
                match ($check->status) {
                    HealthStatus::Critical => SuiteStatus::Critical,
                    HealthStatus::Warning => SuiteStatus::Warning,
                    HealthStatus::Ok => SuiteStatus::Ok,
                },
                (null === $check->messageKey ? null : $this->translated('dashboard.health.detail.'.$check->messageKey, $check->parameters)) ?? $check->summary,
                $url,
            );
        }
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function translated(string $key, array $parameters = []): ?string
    {
        $text = $this->translator?->trans($key, $parameters, 'tollbooth');

        return null === $text || $text === $key ? null : $text;
    }
}
