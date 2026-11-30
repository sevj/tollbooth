<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Psr\Clock\ClockInterface;
use Tollbooth\Core\Health\CheckResult;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Inbound\Expectation\Expectations;
use Tollbooth\Inbound\Health\InboundSourceCheck;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Source;
use Tollbooth\Inbound\SourceRegistry;

/**
 * What the inbound screens show about each source: its health, its last day, its last poll.
 *
 * @internal
 */
final readonly class InboundBoard
{
    public function __construct(
        private SourceRegistry $sources,
        private ReceptionStoreInterface $store,
        private Expectations $expectations,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @return list<array{source: Source, health: CheckResult, findings: list<array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}>, expectation: string, last: ?\DateTimeImmutable, counts: array<string, int>, received: int, poll: ?\Tollbooth\Inbound\PollState}>
     */
    public function rows(): array
    {
        $rows = array_map($this->row(...), array_values($this->sources->all()));
        usort($rows, static fn (array $a, array $b): int => [self::rank($b['health']->status), $a['source']->name] <=> [self::rank($a['health']->status), $b['source']->name]);

        return $rows;
    }

    /**
     * @return array{source: Source, health: CheckResult, findings: list<array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}>, expectation: string, last: ?\DateTimeImmutable, counts: array<string, int>, received: int, poll: ?\Tollbooth\Inbound\PollState}|null
     */
    public function source(string $name): ?array
    {
        return $this->sources->has($name) ? $this->row($this->sources->get($name)) : null;
    }

    public function problems(): int
    {
        $problems = 0;
        foreach ($this->sources->all() as $source) {
            if (HealthStatus::Ok !== $this->check($source)->status) {
                ++$problems;
            }
        }

        return $problems;
    }

    /**
     * When the last reception of a source that failed or went to quarantine came in, over the last 24 hours.
     */
    public function lastFailedAt(string $source): ?\DateTimeImmutable
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        return ($this->store->find(new ReceptionQuery($source, [ReceptionState::Failed, ReceptionState::Quarantined], $now->modify('-24 hours'), 1))[0] ?? null)?->receivedAt;
    }

    public function has(string $name): bool
    {
        return $this->sources->has($name);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->sources->all());
    }

    /**
     * @return array{source: Source, health: CheckResult, findings: list<array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}>, expectation: string, last: ?\DateTimeImmutable, counts: array<string, int>, received: int, poll: ?\Tollbooth\Inbound\PollState}
     */
    private function row(Source $source): array
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $counts = $this->store->counts($source->name, $now->modify('-24 hours'));
        $expectation = $this->expectations->state($source);

        return [
            'source' => $source,
            'health' => $this->check($source),
            'findings' => $this->checker($source)->findings(),
            'expectation' => $expectation->status->value,
            'last' => $expectation->lastReceivedAt ?? $this->store->lastReceivedAt($source->name),
            'counts' => $counts,
            'received' => array_sum(array_diff_key($counts, [ReceptionState::Rejected->value => 0])),
            'poll' => $source->isPolled() ? $this->store->pollState($source->name) : null,
        ];
    }

    private function check(Source $source): CheckResult
    {
        return $this->checker($source)->check();
    }

    private function checker(Source $source): InboundSourceCheck
    {
        return new InboundSourceCheck($source->name, $this->sources, $this->store, $this->expectations, $this->clock);
    }

    private static function rank(HealthStatus $status): int
    {
        return match ($status) {
            HealthStatus::Critical => 2,
            HealthStatus::Warning => 1,
            HealthStatus::Ok => 0,
        };
    }
}
