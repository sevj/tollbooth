<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Health;

use Psr\Clock\ClockInterface;
use Tollbooth\Core\Health\CheckResult;
use Tollbooth\Core\Health\HealthCheckInterface;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Inbound\Duration;
use Tollbooth\Inbound\Expectation\Expectations;
use Tollbooth\Inbound\Expectation\ExpectationStatus;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\SourceRegistry;

/**
 * One check per inbound source, worst problem first: its expectation, its polls, the access the partner
 * gave us, refused deliveries and failed handling.
 *
 * @internal
 */
final readonly class InboundSourceCheck implements HealthCheckInterface
{
    public const int REJECTED_PER_HOUR = 5;

    public function __construct(
        private string $source,
        private SourceRegistry $sources,
        private ReceptionStoreInterface $store,
        private Expectations $expectations,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function name(): string
    {
        return 'inbound.'.$this->source;
    }

    public function check(): CheckResult
    {
        $source = $this->sources->get($this->source);
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        try {
            $expectation = $this->expectations->state($source);
            $lastHour = $this->store->counts($source->name, $now->modify('-1 hour'));
            $lastDay = $this->store->counts($source->name, $now->modify('-24 hours'));
            $poll = $source->isPolled() ? $this->store->pollState($source->name) : null;
        } catch (\Throwable $exception) {
            return CheckResult::critical(\sprintf('The receptions of %s cannot be read: %s', $source->name, $exception->getMessage()));
        }

        $findings = [];
        if (ExpectationStatus::Missing === $expectation->status) {
            $findings[] = [HealthStatus::Critical, $expectation->summary];
        } elseif (ExpectationStatus::Late === $expectation->status) {
            $findings[] = [HealthStatus::Warning, $expectation->summary];
        }

        if (null !== $poll?->error) {
            $findings[] = [HealthStatus::Critical, \sprintf('The last poll of %s failed: %s', $source->partner, $poll->error)];
        }
        $period = self::period($source->pollEvery);
        if ($source->isPolled() && null !== $period && (null === $poll || $now->getTimestamp() - $poll->polledAt->getTimestamp() > 3 * $period)) {
            $findings[] = [HealthStatus::Critical, null === $poll ? 'Never polled: is tollbooth:inbound:poll scheduled?' : \sprintf('Not polled since %s: is tollbooth:inbound:poll scheduled?', $poll->polledAt->format('Y-m-d H:i'))];
        }

        if (null !== $source->credentialsExpireAt) {
            $days = (int) floor(($source->credentialsExpireAt->getTimestamp() - $now->getTimestamp()) / 86400);
            if ($days < 0) {
                $findings[] = [HealthStatus::Critical, \sprintf('The access %s gave us expired on %s.', $source->partner, $source->credentialsExpireAt->format('Y-m-d'))];
            } elseif ($days <= 30) {
                $findings[] = [$days <= 7 ? HealthStatus::Critical : HealthStatus::Warning, \sprintf('The access %s gave us expires in %d day%s (%s).', $source->partner, $days, 1 === $days ? '' : 's', $source->credentialsExpireAt->format('Y-m-d'))];
            }
        }

        $rejected = $lastHour[ReceptionState::Rejected->value] ?? 0;
        if ($rejected >= self::REJECTED_PER_HOUR) {
            $findings[] = [HealthStatus::Critical, \sprintf('%d deliveries refused in the last hour: did %s change its secret?', $rejected, $source->partner)];
        }
        $failed = ($lastDay[ReceptionState::Failed->value] ?? 0) + ($lastDay[ReceptionState::Quarantined->value] ?? 0);
        if ($failed > 0) {
            $findings[] = [HealthStatus::Warning, \sprintf('%d reception%s failed or quarantined in the last 24 h, to replay.', $failed, 1 === $failed ? '' : 's')];
        }

        if ([] === $findings) {
            $received = array_sum(array_diff_key($lastDay, [ReceptionState::Rejected->value => 0]));

            return CheckResult::ok(\sprintf('%d received in the last 24 h. %s', $received, ExpectationStatus::None === $expectation->status ? '' : $expectation->summary));
        }

        usort($findings, static fn (array $a, array $b): int => self::rank($b[0]) <=> self::rank($a[0]));

        return new CheckResult($findings[0][0], implode(' ', array_column($findings, 1)));
    }

    private static function period(string $every): ?int
    {
        try {
            return Duration::seconds($every);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function rank(HealthStatus $status): int
    {
        return match ($status) {
            HealthStatus::Critical => 2,
            HealthStatus::Warning => 1,
            default => 0,
        };
    }
}
