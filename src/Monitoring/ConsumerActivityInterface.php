<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring;

/**
 * @internal
 */
interface ConsumerActivityInterface
{
    /**
     * @param list<string> $consumers
     *
     * @return array<string, CallRecord> the latest recorded call of each consumer that has one
     */
    public function lastCalls(array $consumers): array;

    /**
     * @param int               $since     in milliseconds
     * @param list<string>|null $consumers only these consumers, all of them when null
     *
     * @return array<string, int> by consumer, when it last called the group since $since (milliseconds); only its
     *                            server errors with $failed
     */
    public function lastCallTimes(string $group, int $since, bool $failed = false, ?array $consumers = null): array;

    /**
     * The consumers that called most in [$from, $to), as totals() by consumer orders them, and how many there are in all.
     *
     * @return array{consumers: list<array{id: string, label: string}>, count: int}
     */
    public function topConsumers(int $from, int $to, CallQuery $filter, bool $throttledOnly, int $limit): array;

    /**
     * What totals() answers by consumer, for these consumers only: a group may have many more than a page shows.
     *
     * @param list<string> $consumers
     *
     * @return list<Stats>
     */
    public function consumerTotals(array $consumers, int $from, int $to, string $group): array;

    /**
     * @param list<string> $consumers
     *
     * @return array<string, array<string, int>> by consumer, its calls to each endpoint in [$from, $to)
     */
    public function callsByEndpoint(array $consumers, int $from, int $to, ?string $group = null): array;

    /**
     * @return array<string, int> the most calls each consumer made in a single minute of [$from, $to)
     */
    public function minutePeaks(int $from, int $to): array;
}
