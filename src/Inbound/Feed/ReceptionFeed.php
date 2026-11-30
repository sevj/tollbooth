<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Feed;

use Psr\Clock\ClockInterface;
use Switchyard\Contracts\Inbound\FeedItem;
use Switchyard\Contracts\Inbound\FeedSource;
use Switchyard\Contracts\Inbound\ReceptionFeedInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Source;
use Tollbooth\Inbound\SourceRegistry;
use Tollbooth\Inbound\Storage\ContentStoreInterface;

/**
 * The receptions of the sources marked `pull: true`, read in batches by another product (a Fluxx step).
 * The consumer's reference is kept on each reception it holds, then as what the reception started.
 *
 * @internal
 */
final readonly class ReceptionFeed implements ReceptionFeedInterface
{
    public function __construct(
        private SourceRegistry $sources,
        private ReceptionStoreInterface $store,
        private ContentStoreInterface $contents,
        private ReceptionHandling $handling,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function sources(): array
    {
        $sources = [];
        foreach ($this->pullSources() as $source) {
            $sources[] = new FeedSource($source->name, $source->partner, $source->channel->value, $source->name, $this->store->waiting($source->name)['count']);
        }

        return $sources;
    }

    public function claim(string $source, ObjectReference $consumer, int $limit, \DateTimeImmutable $leaseUntil): array
    {
        if (!isset($this->pullSources()[$source])) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an inbound source marked "pull: true".', $source));
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('A claim takes at least 1 reception, %d asked.', $limit));
        }

        return array_map(self::item(...), $this->store->claim($source, (string) $consumer, $limit, $leaseUntil, $this->now()));
    }

    public function renew(ObjectReference $consumer, \DateTimeImmutable $leaseUntil): int
    {
        return $this->store->renew((string) $consumer, $leaseUntil);
    }

    public function open(ObjectReference $consumer, string $receptionId)
    {
        $reception = $this->held($consumer, $receptionId) ?? throw new \InvalidArgumentException(\sprintf('%s does not hold the reception %s.', $consumer, $receptionId));
        if (null === $reception->contentPath) {
            throw new \RuntimeException(\sprintf('The content of reception %s is no longer kept.', $receptionId));
        }

        return $this->contents->readStream($reception->contentPath);
    }

    public function fail(ObjectReference $consumer, string $receptionId, string $reason): void
    {
        $reception = $this->held($consumer, $receptionId);
        if (null !== $reception) {
            $this->handling->settle($reception, false, $reason, (string) $consumer);
        }
    }

    public function finish(ObjectReference $consumer, bool $succeeded, ?string $reason = null): void
    {
        foreach ($this->store->held((string) $consumer) as $reception) {
            $this->handling->settle($reception, $succeeded, $succeeded ? null : ($reason ?? 'The run that read it failed.'), (string) $consumer);
        }
    }

    public function release(ObjectReference $consumer): void
    {
        $this->store->release((string) $consumer);
    }

    /**
     * @return array<string, Source>
     */
    private function pullSources(): array
    {
        return array_filter($this->sources->all(), static fn (Source $source): bool => $source->pull);
    }

    private function held(ObjectReference $consumer, string $receptionId): ?Reception
    {
        $reception = $this->store->get($receptionId);

        return null !== $reception && $reception->claimedBy === (string) $consumer && ReceptionState::Claimed === $reception->state ? $reception : null;
    }

    private static function item(Reception $reception): FeedItem
    {
        return new FeedItem(
            $reception->id,
            $reception->source,
            $reception->receivedAt,
            new ObjectReference('tollbooth', 'reception', $reception->id),
            $reception->externalId,
            $reception->contentType,
            $reception->size,
            array_filter($reception->metadata, static fn (string $key): bool => !str_starts_with($key, 'header.'), \ARRAY_FILTER_USE_KEY),
        );
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
