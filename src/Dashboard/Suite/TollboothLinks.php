<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Psr\Log\LoggerInterface;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Link\LinkActivity;
use Switchyard\Contracts\Link\LinkActivityProviderInterface;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;
use Switchyard\Contracts\Link\LinkProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Link\LinkCauseResolverInterface;
use Switchyard\Kit\Link\LinkOriginProviderInterface;
use Switchyard\Kit\Reference\ReferencePreloaderInterface;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Source;
use Tollbooth\Inbound\SourceRegistry;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\ConsumerActivityInterface;

/**
 * Tollbooth's links (links.md, section 3), from its configuration:
 *
 *  - partner → tollbooth:source:<name>, delivers, for every source;
 *  - tollbooth:source:<name> → fluxx:workflow:<code>, starts, for a source with "workflow";
 *  - tollbooth:source:<name> → signalbox:channel:<partner>, answers, for a source with "outcomes" on files
 *    (Signalbox names a file channel after its partner), or → product:signalbox for mails and calls;
 *  - partner → tollbooth:api:<group>, delivers, for an API consumer with "partner", or system → tollbooth:api:<group> with "system".
 *
 * What it saw: the receptions of each source, and the calls of each consumer tied to a partner, server
 * errors counting as failures. The handlers and outcome readers it runs give the start of a #[Link] on them.
 *
 * @internal
 */
final readonly class TollboothLinks implements LinkProviderInterface, LinkActivityProviderInterface, LinkOriginProviderInterface, LinkCauseResolverInterface, ReferencePreloaderInterface
{
    public const string PRODUCT = 'tollbooth';

    /**
     * @param list<string>                                   $groups    the API groups
     * @param array<string, array{end: string, api: string}> $consumers by consumer id: the partner or host system it belongs to ("partner:x", "system:x") and the one API its key opens
     */
    public function __construct(
        private array $groups,
        private array $consumers,
        private ?SourceRegistry $sources = null,
        private ?ReceptionStoreInterface $receptions = null,
        private ?CallReaderInterface $calls = null,
        private ?LoggerInterface $logger = null,
        private ?ReferencedObjects $objects = null,
    ) {
    }

    public function links(): iterable
    {
        foreach ($this->sources?->all() ?? [] as $source) {
            $end = self::source($source->name);
            yield new Link(LinkEnd::partner($source->partner), $end, LinkKind::Delivers, self::PRODUCT, $source->channel->value);
            if (null !== $source->workflow) {
                yield new Link($end, LinkEnd::fromString('fluxx:workflow:'.$source->workflow), LinkKind::Starts, self::PRODUCT);
            }
            if (null !== $source->outcomes) {
                yield new Link($end, self::answered($source), LinkKind::Answers, self::PRODUCT);
            }
        }

        foreach ($this->consumers as $consumer) {
            yield new Link(LinkEnd::fromString($consumer['end']), self::api($consumer['api']), LinkKind::Delivers, self::PRODUCT);
        }
    }

    public function activity(\DateTimeImmutable $since): iterable
    {
        foreach ($this->sources?->all() ?? [] as $source) {
            try {
                yield from $this->sourceActivity($source, $since);
            } catch (\Throwable $exception) {
                $this->logger?->warning('Tollbooth could not read the receptions of {source}: {message}', ['source' => $source->name, 'message' => $exception->getMessage()]);
            }
        }

        if (null === $this->calls || [] === $this->consumers) {
            return;
        }
        $from = $since->getTimestamp();
        $to = time() + 1;
        foreach ($this->groups as $group) {
            try {
                // When each consumer last called, and last failed, for the whole group at once rather than one by one.
                $activity = $this->calls instanceof ConsumerActivityInterface ? $this->calls : null;
                // Only the consumers the yard plan draws: a group may have many more.
                $drawn = array_map(strval(...), array_keys(array_filter($this->consumers, static fn (array $consumer): bool => $consumer['api'] === $group)));
                if ([] === $drawn) {
                    continue;
                }
                $lastAt = $activity?->lastCallTimes($group, $from * 1000, consumers: $drawn);
                $lastFailedAt = null;
                foreach (null !== $activity ? $activity->consumerTotals($drawn, $from, $to, $group) : $this->calls->totals($from, $to, 'consumer', new CallQuery(group: $group)) as $stats) {
                    $consumer = $this->consumers[$stats->key] ?? null;
                    // A key used on another API than its own is refused (403) on every call: no track, no traffic.
                    if (null === $consumer || 0 === $stats->calls || $consumer['api'] !== $group) {
                        continue;
                    }
                    if (null !== $activity && null !== $lastAt) {
                        $last = $lastAt[$stats->key] ?? null;
                        $lastFailed = $stats->serverErrors > 0 ? (($lastFailedAt ??= $activity->lastCallTimes($group, $from * 1000, true, $drawn))[$stats->key] ?? null) : null;
                    } else {
                        $last = ($this->calls->recent(new CallQuery(group: $group, consumerId: $stats->key, limit: 1))[0] ?? null)?->occurredAt;
                        $lastFailed = $stats->serverErrors > 0 ? ($this->calls->recent(new CallQuery(group: $group, consumerId: $stats->key, statusClass: 5, limit: 1))[0] ?? null)?->occurredAt : null;
                    }

                    yield new LinkActivity(
                        new Link(LinkEnd::fromString($consumer['end']), self::api($group), LinkKind::Delivers, self::PRODUCT),
                        $stats->calls,
                        min($stats->serverErrors, $stats->calls),
                        null === $last ? null : self::at($last),
                        null === $lastFailed ? null : self::at($lastFailed),
                    );
                }
            } catch (\Throwable $exception) {
                $this->logger?->warning('Tollbooth could not read the calls of {group}: {message}', ['group' => $group, 'message' => $exception->getMessage()]);
            }
        }
    }

    public function origins(string $class): iterable
    {
        foreach ($this->sources?->all() ?? [] as $source) {
            if ($class === $source->handler || $class === ($source->outcomes['reader'] ?? null)) {
                yield self::source($source->name);
            }
        }
    }

    /**
     * @return iterable<LinkActivity>
     */
    private function sourceActivity(Source $source, \DateTimeImmutable $since): iterable
    {
        if (null === $this->receptions) {
            return;
        }
        $counts = $this->receptions->counts($source->name, $since);
        unset($counts[ReceptionState::Duplicate->value]);
        $total = array_sum($counts);
        if (0 === $total) {
            return;
        }

        $failedStates = [ReceptionState::Failed, ReceptionState::Quarantined, ReceptionState::Rejected];
        $failed = array_sum(array_map(static fn (ReceptionState $state): int => $counts[$state->value] ?? 0, $failedStates));
        $lastFailed = $failed > 0 ? ($this->receptions->find(new ReceptionQuery($source->name, $failedStates, $since, 1))[0] ?? null) : null;
        $lastAt = $this->receptions->lastReceivedAt($source->name);
        $end = self::source($source->name);

        yield new LinkActivity(new Link(LinkEnd::partner($source->partner), $end, LinkKind::Delivers, self::PRODUCT), $total, $failed, $lastAt, $lastFailed?->receivedAt);

        if (null !== $source->workflow) {
            $handled = $counts[ReceptionState::Handled->value] ?? 0;
            $notStarted = $counts[ReceptionState::Failed->value] ?? 0;
            if ($handled + $notStarted > 0) {
                yield new LinkActivity(
                    new Link($end, LinkEnd::fromString('fluxx:workflow:'.$source->workflow), LinkKind::Starts, self::PRODUCT),
                    $handled + $notStarted,
                    $notStarted,
                    $lastAt,
                    $notStarted > 0 ? $lastFailed?->receivedAt : null,
                );
            }
        }
    }

    private static function answered(Source $source): LinkEnd
    {
        return 'file' === ($source->outcomes['kind'] ?? null)
            ? LinkEnd::fromString('signalbox:channel:'.$source->partner)
            : LinkEnd::product('signalbox');
    }

    public static function source(string $name): LinkEnd
    {
        return LinkEnd::fromString('tollbooth:source:'.$name);
    }

    public static function api(string $group): LinkEnd
    {
        return LinkEnd::fromString('tollbooth:api:'.$group);
    }

    private static function at(int $milliseconds): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@'.intdiv($milliseconds, 1000));
    }

    public function preload(array $references): void
    {
        $this->objects?->preload($references);
    }

    /**
     * A reception or an API call as the cause of what it started (a Fluxx run a host handler launched): the source
     * it came in by, or the API it called, so that traffic counts on their declared links.
     */
    public function origin(ObjectReference $cause): ?LinkEnd
    {
        if (self::PRODUCT !== $cause->product) {
            return null;
        }
        try {
            return match ($cause->type) {
                'reception' => null === ($reception = $this->objects?->reception($cause->id)) ? null : self::source($reception->source),
                'call' => null === ($call = $this->objects?->call($cause->id)) ? null : self::api($call->group),
                default => null,
            };
        } catch (\Throwable $exception) {
            $this->logger?->warning('Tollbooth could not read {cause}: {message}', ['cause' => (string) $cause, 'message' => $exception->getMessage()]);

            return null;
        }
    }
}
