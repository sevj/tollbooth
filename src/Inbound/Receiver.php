<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Psr\Clock\ClockInterface;
use Tollbooth\Inbound\Messenger\HandleReception;
use Tollbooth\Inbound\Storage\ContentStoreInterface;
use Tollbooth\Inbound\Storage\RoutedContentStore;

/**
 * @internal
 */
final readonly class Receiver
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private ContentStoreInterface $contents,
        private ReceptionDispatcher $dispatcher,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @param resource|string       $content
     * @param array<string, string> $metadata
     */
    public function receive(Source $source, mixed $content, ?string $externalId, ?string $contentType, array $metadata = [], ?string $verification = null): Reception
    {
        $stream = self::buffer($content);
        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            $fingerprint = hash_final($context);
            $size = (int) ftell($stream);
            rewind($stream);

            $now = $this->now();
            $id = ReceptionId::generate($now);
            $original = 'none' === $source->deduplicateBy ? null : $this->store->original(
                $source->name,
                $externalId,
                $fingerprint,
                $source->deduplicateBy,
                null === $source->deduplicateWithin ? null : $now->modify(\sprintf('-%d seconds', $source->deduplicateWithin)),
            );
            if (null !== $original) {
                $reception = new Reception($id, $source->name, $source->channel, ReceptionState::Duplicate, $now, $externalId, $fingerprint, $size, $contentType, null, $metadata, $verification, duplicateOf: $original);
                $this->store->add($reception);

                return $reception;
            }

            $path = ('database' === $source->contents ? RoutedContentStore::DATABASE_PREFIX : '').\sprintf('%s/%s/%s', $source->name, $now->format('Y/m/d'), $id);
            $this->contents->write($path, $stream);
        } finally {
            fclose($stream);
        }

        $reception = new Reception($id, $source->name, $source->channel, ReceptionState::Received, $now, $externalId, $fingerprint, $size, $contentType, $path, $metadata, $verification);
        $this->store->add($reception);
        // A pull source's receptions wait for a workflow step to claim them.
        if (!$source->pull) {
            $this->dispatcher->dispatch(new HandleReception($id));
        }

        return $reception;
    }

    /**
     * @param array<string, string> $metadata
     */
    public function reject(Source $source, int $size, string $reason, array $metadata = []): Reception
    {
        $now = $this->now();
        $reception = new Reception(ReceptionId::generate($now), $source->name, $source->channel, ReceptionState::Rejected, $now, null, '', $size, null, null, $metadata, $reason);
        $this->store->add($reception);

        return $reception;
    }

    /**
     * @param resource|string $content
     *
     * @return resource
     */
    private static function buffer(mixed $content)
    {
        $buffer = fopen('php://temp/maxmemory:2097152', 'w+');
        if (false === $buffer) {
            throw new \RuntimeException('Could not open a temporary stream for the inbound content.');
        }
        if (\is_string($content)) {
            fwrite($buffer, $content);
        } else {
            stream_copy_to_stream($content, $buffer);
        }
        rewind($buffer);

        return $buffer;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
