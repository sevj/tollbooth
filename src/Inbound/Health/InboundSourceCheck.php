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
 *
 * @phpstan-type SourceFinding array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}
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
        return self::result($this->findings());
    }

    /**
     * @param non-empty-list<SourceFinding> $findings as findings() gives them
     */
    public static function result(array $findings): CheckResult
    {
        $worst = $findings[0];

        return new CheckResult(
            $worst['status'],
            implode(' ', array_column($findings, 'text')),
            1 === \count($findings) ? 'inbound.'.$worst['key'] : null,
            1 === \count($findings) ? $worst['parameters'] : [],
        );
    }

    public function facts(): SourceFacts
    {
        $source = $this->sources->get($this->source);
        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        return new SourceFacts(
            $this->expectations->state($source),
            $this->store->counts($source->name, $now->modify('-24 hours')),
            $source->isPolled() ? $this->store->pollState($source->name) : null,
        );
    }

    /**
     * What is wrong with the source, worst first; one "ok" finding when nothing is.
     *
     * @param SourceFacts|null $facts when already read
     *
     * @return non-empty-list<SourceFinding>
     */
    public function findings(?SourceFacts $facts = null): array
    {
        $source = $this->sources->get($this->source);
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $partner = ['%partner%' => $source->partner];
        try {
            $facts ??= $this->facts();
            $lastHour = $this->store->counts($source->name, $now->modify('-1 hour'));
        } catch (\Throwable $exception) {
            return [self::finding(HealthStatus::Critical, 'unreadable', ['%error%' => $exception->getMessage()], \sprintf('The receptions of %s cannot be read: %s', $source->name, $exception->getMessage()))];
        }

        $expectation = $facts->expectation;
        $lastDay = $facts->lastDay;
        $poll = $facts->poll;

        $findings = [];
        if (ExpectationStatus::Missing === $expectation->status || ExpectationStatus::Late === $expectation->status) {
            $findings[] = self::finding(ExpectationStatus::Missing === $expectation->status ? HealthStatus::Critical : HealthStatus::Warning, 'expect.'.$expectation->key, $expectation->parameters, $expectation->summary);
        }

        if (null !== $poll?->error) {
            $findings[] = self::finding(HealthStatus::Critical, 'poll_failed', $partner + ['%error%' => $poll->error], \sprintf('The last poll of %s failed: %s', $source->partner, $poll->error));
        }
        $period = self::period($source->pollEvery);
        if ($source->isPolled() && null !== $period && (null === $poll || $now->getTimestamp() - $poll->polledAt->getTimestamp() > 3 * $period)) {
            $findings[] = null === $poll
                ? self::finding(HealthStatus::Critical, 'never_polled', [], 'Never polled: is tollbooth:inbound:poll scheduled?')
                : self::finding(HealthStatus::Critical, 'not_polled', ['%since%' => $poll->polledAt->format('Y-m-d H:i')], \sprintf('Not polled since %s: is tollbooth:inbound:poll scheduled?', $poll->polledAt->format('Y-m-d H:i')));
        }

        if (null !== $source->credentialsExpireAt) {
            $days = (int) floor(($source->credentialsExpireAt->getTimestamp() - $now->getTimestamp()) / 86400);
            $date = $source->credentialsExpireAt->format('Y-m-d');
            if ($days < 0) {
                $findings[] = self::finding(HealthStatus::Critical, 'access_expired', $partner + ['%date%' => $date], \sprintf('The access %s gave us expired on %s.', $source->partner, $date));
            } elseif ($days <= 30) {
                $findings[] = self::finding($days <= 7 ? HealthStatus::Critical : HealthStatus::Warning, 'access_expires', $partner + ['%count%' => $days, '%date%' => $date], \sprintf('The access %s gave us expires in %d day%s (%s).', $source->partner, $days, 1 === $days ? '' : 's', $date));
            }
        }

        // A pull source waits for a workflow step: receptions piling up mean no run comes to read them.
        if ($source->pull) {
            $waiting = $this->store->waiting($source->name);
            $threshold = max(3600, 3 * ($period ?? 0));
            if (null !== $waiting['oldest'] && $now->getTimestamp() - $waiting['oldest']->getTimestamp() > $threshold) {
                $hours = intdiv($now->getTimestamp() - $waiting['oldest']->getTimestamp(), 3600);
                $findings[] = self::finding(HealthStatus::Warning, 'waiting', ['%count%' => $waiting['count'], '%hours%' => $hours], \sprintf('%d reception%s waiting for %d h: is the workflow that reads them scheduled?', $waiting['count'], 1 === $waiting['count'] ? '' : 's', $hours));
            }
        }

        // Receptions held for a while: what they wait for (a run on the same object) does not end, and they will fail.
        $holding = $this->store->holding($source->name);
        if (null !== $holding['oldest'] && $now->getTimestamp() - $holding['oldest']->getTimestamp() > intdiv($source->maxHold, 2)) {
            $minutes = intdiv($now->getTimestamp() - $holding['oldest']->getTimestamp(), 60);
            $findings[] = self::finding(HealthStatus::Warning, 'held', ['%count%' => $holding['count'], '%minutes%' => $minutes], \sprintf('%d reception%s held for %d min: what they wait for does not end.', $holding['count'], 1 === $holding['count'] ? '' : 's', $minutes));
        }

        $rejected = $lastHour[ReceptionState::Rejected->value] ?? 0;
        if ($rejected >= self::REJECTED_PER_HOUR) {
            $findings[] = self::finding(HealthStatus::Critical, 'rejected', $partner + ['%count%' => $rejected], \sprintf('%d deliveries refused in the last hour: did %s change its secret?', $rejected, $source->partner));
        }
        $failed = ($lastDay[ReceptionState::Failed->value] ?? 0) + ($lastDay[ReceptionState::Quarantined->value] ?? 0);
        if ($failed > 0) {
            $findings[] = self::finding(HealthStatus::Warning, 'to_replay', ['%count%' => $failed], \sprintf('%d reception%s failed or quarantined in the last 24 h, to replay.', $failed, 1 === $failed ? '' : 's'));
        }

        if ([] === $findings) {
            $received = array_sum(array_diff_key($lastDay, [ReceptionState::Rejected->value => 0]));
            $text = \sprintf('%d received in the last 24 h.', $received);
            if (ExpectationStatus::None === $expectation->status) {
                return [self::finding(HealthStatus::Ok, 'ok', ['%count%' => $received], $text)];
            }

            return [self::finding(HealthStatus::Ok, 'expect.'.$expectation->key, $expectation->parameters + ['%count%' => $received], $text.' '.$expectation->summary)];
        }

        usort($findings, static fn (array $a, array $b): int => self::rank($b['status']) <=> self::rank($a['status']));

        return $findings;
    }

    /**
     * @param array<string, int|string> $parameters
     *
     * @return SourceFinding
     */
    private static function finding(HealthStatus $status, string $key, array $parameters, string $text): array
    {
        return ['status' => $status, 'key' => $key, 'parameters' => $parameters, 'text' => $text];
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
            HealthStatus::Ok => 0,
        };
    }
}
