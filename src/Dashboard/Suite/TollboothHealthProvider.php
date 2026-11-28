<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Kit\Health\HealthCheck;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Health\HealthStatus as SuiteStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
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
                $check->name,
                match ($check->status) {
                    HealthStatus::Critical => SuiteStatus::Critical,
                    HealthStatus::Warning => SuiteStatus::Warning,
                    HealthStatus::Ok => SuiteStatus::Ok,
                },
                $check->summary,
                $url,
            );
        }
    }
}
