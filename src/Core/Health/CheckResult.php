<?php

declare(strict_types=1);

namespace Tollbooth\Core\Health;

final readonly class CheckResult
{
    /**
     * @param ?string                   $messageKey a key of the `tollbooth` translation domain, under dashboard.health.detail, that says $summary in the dashboard's language
     * @param array<string, int|string> $parameters
     */
    public function __construct(
        public HealthStatus $status,
        public string $summary,
        public ?string $messageKey = null,
        public array $parameters = [],
    ) {
    }

    /**
     * @param array<string, int|string> $parameters
     */
    public static function ok(string $summary, ?string $messageKey = null, array $parameters = []): self
    {
        return new self(HealthStatus::Ok, $summary, $messageKey, $parameters);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    public static function warning(string $summary, ?string $messageKey = null, array $parameters = []): self
    {
        return new self(HealthStatus::Warning, $summary, $messageKey, $parameters);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    public static function critical(string $summary, ?string $messageKey = null, array $parameters = []): self
    {
        return new self(HealthStatus::Critical, $summary, $messageKey, $parameters);
    }
}
