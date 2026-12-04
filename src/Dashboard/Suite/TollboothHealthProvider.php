<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Kit\Health\HealthCheck;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Health\HealthStatus as SuiteStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Health\HealthRunner;

/**
 * Tollbooth's checks in its block of the suite's general page, with how long each took, then its findings:
 * worth a look (warning) or for information, they do not change the status.
 *
 * @internal
 */
final class TollboothHealthProvider implements HealthCheckProviderInterface, ResetInterface
{
    /** @var list<HealthCheck>|null the suite's report and its alert signals both ask for them */
    private ?array $gathered = null;

    public function __construct(
        private readonly HealthRunner $runner,
        private readonly UrlGeneratorInterface $urls,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function checks(): iterable
    {
        return $this->gathered ??= iterator_to_array($this->gather(), false);
    }

    public function reset(): void
    {
        $this->gathered = null;
    }

    /**
     * @return iterable<HealthCheck>
     */
    private function gather(): iterable
    {
        $report = $this->runner->run();

        foreach ($report->checks as $check) {
            $source = str_starts_with($check->name, 'inbound.') ? substr($check->name, 8) : null;
            yield new HealthCheck(
                $check->name,
                (null !== $source ? $this->translated('dashboard.health.label.inbound', ['%source%' => $source]) : $this->translated('dashboard.health.label.'.$check->name)) ?? ucfirst(str_replace('_', ' ', $check->name)),
                match ($check->status) {
                    HealthStatus::Critical => SuiteStatus::Critical,
                    HealthStatus::Warning => SuiteStatus::Warning,
                    HealthStatus::Ok => SuiteStatus::Ok,
                },
                (null === $check->messageKey ? null : $this->translated('dashboard.health.detail.'.$check->messageKey, $check->parameters)) ?? $check->summary,
                null === $source ? null : $this->url(DashboardRouteProvider::INBOUND_SOURCE, ['source' => $source]),
                $check->duration,
            );
        }

        foreach ($report->findings as $index => $finding) {
            yield new HealthCheck(
                'finding.'.($index + 1),
                $this->translated('dashboard.health.finding') ?? 'Finding',
                $finding->warning ? SuiteStatus::Warning : SuiteStatus::Info,
                $finding->message,
            );
        }
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters): ?string
    {
        try {
            return $this->urls->generate($route, $parameters);
        } catch (\Throwable) {
            return null;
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
