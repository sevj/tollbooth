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
     * The id of the first reception of this source with the same external id or fingerprint.
     */
    public function original(string $source, ?string $externalId, string $fingerprint): ?string;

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
