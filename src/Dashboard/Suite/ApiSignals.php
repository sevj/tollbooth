<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Psr\Clock\ClockInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\AlertAttribute;
use Switchyard\Contracts\Signal\AlertType;
use Switchyard\Contracts\Signal\AlertTypeProviderInterface;
use Switchyard\Contracts\Signal\Measure;
use Switchyard\Contracts\Signal\Severity;
use Switchyard\Contracts\Signal\SignalKind;
use Switchyard\Contracts\Signal\SignalState;
use Switchyard\Contracts\Signal\SignalStateProviderInterface;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\Stats;

/**
 * The health of the APIs as states an alerting product (Flagman) watches: the server error rate and the p95
 * latency of each endpoint, and the consumers refused for their quota, over the last minutes. Needs the
 * monitoring.
 *
 * @internal
 */
final readonly class ApiSignals implements AlertTypeProviderInterface, SignalStateProviderInterface
{
    public const string ERRORS = 'tollbooth.api.errors';
    public const string LATENCY = 'tollbooth.api.latency';
    public const string QUOTA = 'tollbooth.api.quota';
    /** Seconds of traffic each state looks at. */
    public const int WINDOW = 900;
    /** Fewer calls than this over the window says nothing about an endpoint's errors or latency. */
    public const int MIN_CALLS = 20;

    public function __construct(
        private GroupCatalog $groups,
        private CallReaderInterface $calls,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function alertTypes(): array
    {
        $endpoints = [];
        foreach ($this->groups->names() as $group) {
            foreach ($this->groups->endpoints($group) as $endpoint) {
                $endpoints[] = $endpoint->name;
            }
        }
        $api = new AlertAttribute('api', 'dashboard.signal.api', $this->groups->names());
        $endpoint = new AlertAttribute('endpoint', 'dashboard.signal.endpoint', array_values(array_unique($endpoints)));

        return [
            new AlertType(self::ERRORS, SignalKind::State, 'dashboard.signal.errors', 'tollbooth', [$api, $endpoint], new Measure('%', true, 5.0), Severity::Critical),
            new AlertType(self::LATENCY, SignalKind::State, 'dashboard.signal.latency', 'tollbooth', [$api, $endpoint], new Measure('ms', true, 1000.0), Severity::Warning),
            new AlertType(self::QUOTA, SignalKind::State, 'dashboard.signal.quota', 'tollbooth', [new AlertAttribute('consumer', 'dashboard.signal.consumer')], new Measure('calls', true, 1.0), Severity::Warning),
        ];
    }

    public function states(): iterable
    {
        $now = ($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp();
        $from = $now - self::WINDOW;
        $names = $this->endpointNames();

        foreach ($this->calls->totals($from, $now + 60, 'endpoint') as $stats) {
            $endpoint = $names[$stats->key] ?? null;
            if (null === $endpoint || $stats->calls < self::MIN_CALLS) {
                continue;
            }
            [$group, $name] = $endpoint;
            $subject = new ObjectReference('tollbooth', 'endpoint', $group.'/'.$name);
            $attributes = ['api' => $group, 'endpoint' => $name];
            $rate = round($stats->serverErrors / $stats->calls * 100, 1);
            yield new SignalState(self::ERRORS, $subject, \sprintf('%s: %s%% server errors over the last 15 min.', $name, $rate), $attributes, $rate);
            $p95 = $stats->percentile(0.95);
            if (null !== $p95) {
                yield new SignalState(self::LATENCY, $subject, \sprintf('%s: p95 at %d ms over the last 15 min.', $name, (int) round($p95)), $attributes, round($p95, 1));
            }
        }

        foreach ($this->calls->totals($from, $now + 60, 'consumer') as $stats) {
            if ($stats->throttled > 0 && !str_starts_with($stats->key, 'ip:')) {
                yield $this->quota($stats);
            }
        }
    }

    private function quota(Stats $stats): SignalState
    {
        return new SignalState(
            self::QUOTA,
            new ObjectReference('tollbooth', 'consumer', $stats->key),
            \sprintf('%s: %d calls refused for its quota over the last 15 min.', $stats->label, $stats->throttled),
            ['consumer' => $stats->label],
            (float) $stats->throttled,
        );
    }

    /**
     * @return array<string, array{string, string}> group and endpoint name per route name
     */
    private function endpointNames(): array
    {
        $names = [];
        foreach ($this->groups->names() as $group) {
            foreach ($this->groups->endpoints($group) as $endpoint) {
                $names[$endpoint->routeName()] = [$group, $endpoint->name];
            }
        }

        return $names;
    }
}
