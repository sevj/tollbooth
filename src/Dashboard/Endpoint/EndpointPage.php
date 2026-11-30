<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Endpoint;

use Tollbooth\Core\Metadata\EndpointMetadata;
use Tollbooth\Dashboard\Traffic\TrafficPanel;
use Tollbooth\Monitoring\ErrorGroup;
use Tollbooth\Monitoring\Stats;

/**
 * @internal
 */
final readonly class EndpointPage
{
    /**
     * @param list<PipelineStep> $steps
     * @param array<int, int>    $statuses
     * @param list<Stats>        $buckets
     * @param list<Stats>        $consumers
     * @param list<ErrorGroup>   $errors
     */
    public function __construct(
        public EndpointMetadata $endpoint,
        public string $resource,
        public ?Operation $operation,
        public ?Declaration $declaration,
        public array $steps,
        public ?Stats $stats = null,
        public array $statuses = [],
        public array $buckets = [],
        public array $consumers = [],
        public array $errors = [],
        public ?TimeBreakdown $time = null,
    ) {
    }

    /**
     * The traffic part of the page, null without monitoring.
     */
    public function traffic(): ?TrafficPanel
    {
        return null === $this->stats ? null : new TrafficPanel($this->stats, $this->statuses, $this->buckets, $this->consumers, $this->errors);
    }
}
