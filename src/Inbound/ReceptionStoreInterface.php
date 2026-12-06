<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
interface ReceptionStoreInterface
{
    public function add(Reception $reception): void;

    public function save(Reception $reception): void;

    public function get(string $id): ?Reception;

    /**
     * @param list<string> $ids
     *
     * @return array<string, Reception> by id, the unknown ones left out
     */
    public function getEach(array $ids): array;

    /**
     * Takes up to $limit received receptions of a pull source, oldest first, for $consumer until $leaseUntil.
     * Leases that ended by $now are given back first.
     *
     * @return list<Reception> what this consumer took
     */
    public function claim(string $source, string $consumer, int $limit, \DateTimeImmutable $leaseUntil, \DateTimeImmutable $now): array;

    /**
     * @return list<Reception> the receptions $consumer holds, oldest first
     */
    public function held(string $consumer): array;

    /**
     * @return int how many receptions $consumer holds
     */
    public function renew(string $consumer, \DateTimeImmutable $leaseUntil): int;

    /**
     * Gives back what $consumer holds: received again.
     */
    public function release(string $consumer): int;

    /**
     * Gives back the receptions whose lease ended before $now.
     */
    public function releaseExpired(\DateTimeImmutable $now): int;

    /**
     * @return array{count: int, oldest: ?\DateTimeImmutable} the receptions of a source waiting to be claimed
     */
    public function waiting(string $source): array;

    /**
     * Takes the held receptions due again at $now back to "received", each one for a single caller.
     *
     * @return list<string> the receptions taken, the earliest first
     */
    public function heldDue(\DateTimeImmutable $now, int $limit = 100): array;

    /**
     * @return array{count: int, oldest: ?\DateTimeImmutable} the held receptions of a source, and when the oldest started waiting
     */
    public function holding(string $source): array;

    /**
     * The id of the first reception of this source with the same external id or fingerprint.
     */
    /**
     * The earliest reception of the source this one duplicates, by the source's rule: "either" (same external id or
     * same fingerprint), "external_id" or "content"; only those received since $since when given.
     */
    public function original(string $source, ?string $externalId, string $fingerprint, string $by = 'either', ?\DateTimeImmutable $since = null): ?string;

    public function knows(string $source, string $externalId): bool;

    public function recordPoll(PollState $state): void;

    public function pollState(string $source): ?PollState;

    public function recordAttempt(Attempt $attempt): void;

    /**
     * @return list<Attempt>
     */
    public function attempts(string $receptionId): array;

    /**
     * @return list<Reception>
     */
    public function find(ReceptionQuery $query): array;

    /**
     * @return array<string, int> receptions per state
     */
    public function counts(string $source, \DateTimeImmutable $since): array;

    /**
     * The receptions of every source since $since, grouped by hour in UTC: keys "Y-m-d H", values the receptions
     * and how many of them failed or went to quarantine. The refused ones are left out, as on the inbound screens.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function perHour(\DateTimeImmutable $since): array;

    public function lastReceivedAt(string $source): ?\DateTimeImmutable;

    /**
     * @return array<string, string> content path per reception id
     */
    public function expiredContents(string $source, \DateTimeImmutable $before, int $limit = 500): array;

    /**
     * @param list<string> $ids
     */
    public function forgetContents(array $ids): void;

    public function deleteBefore(string $source, \DateTimeImmutable $before): int;

    /**
     * @return list<string>
     */
    public function setupSql(): array;

    /**
     * @return list<string>
     */
    public function setup(): array;
}
