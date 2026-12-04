<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;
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
 * What the inbound screens show about each source: its health, its last day, its last poll. Read once per request:
 * the page, its menu and each partner's section ask for the same sources.
 *
 * @internal
 *
 * @phpstan-type SourceRow array{source: Source, health: CheckResult, findings: list<array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}>, expectation: string, last: ?\DateTimeImmutable, counts: array<string, int>, received: int, poll: ?\Tollbooth\Inbound\PollState}
 */
final class InboundBoard implements ResetInterface
{
    /** @var array<string, SourceRow> */
    private array $rows = [];
    /** @var array<string, CheckResult> */
    private array $checks = [];

    public function __construct(
        private readonly SourceRegistry $sources,
        private readonly ReceptionStoreInterface $store,
        private readonly Expectations $expectations,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @return list<SourceRow>
     */
    public function rows(): array
    {
        $rows = array_map($this->row(...), array_values($this->sources->all()));
        usort($rows, static fn (array $a, array $b): int => [self::rank($b['health']->status), $a['source']->name] <=> [self::rank($a['health']->status), $b['source']->name]);

        return $rows;
    }

    /**
     * @return SourceRow|null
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

    public function reset(): void
    {
        $this->rows = [];
        $this->checks = [];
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
     * @return SourceRow
     */
    private function row(Source $source): array
    {
        if (isset($this->rows[$source->name])) {
            return $this->rows[$source->name];
        }
        $checker = $this->checker($source);
        $facts = $checker->facts();
        $findings = $checker->findings($facts);

        return $this->rows[$source->name] = [
            'source' => $source,
            'health' => $this->checks[$source->name] = InboundSourceCheck::result($findings),
            'findings' => $findings,
            'expectation' => $facts->expectation->status->value,
            'last' => $facts->expectation->lastReceivedAt,
            'counts' => $facts->lastDay,
            'received' => array_sum(array_diff_key($facts->lastDay, [ReceptionState::Rejected->value => 0])),
            'poll' => $facts->poll,
        ];
    }

    private function check(Source $source): CheckResult
    {
        return $this->checks[$source->name] ??= $this->checker($source)->check();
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
