<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Tollbooth\Inbound\Storage\ContentStoreInterface;

/**
 * @internal
 */
final readonly class Pruner
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private SourceRegistry $sources,
        private ContentStoreInterface $contents,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @return array{contents: int, receptions: int}
     */
    public function prune(): array
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        $contents = 0;
        $receptions = 0;
        // A consumer that died without finishing gives its receptions back once its lease is over.
        $this->store->releaseExpired($now);
        foreach ($this->sources->all() as $source) {
            $before = $now->modify(\sprintf('-%d seconds', $source->contentRetention));
            do {
                $expired = $this->store->expiredContents($source->name, $before);
                foreach ($expired as $path) {
                    try {
                        $this->contents->delete($path);
                    } catch (FilesystemException) {
                    }
                }
                $this->store->forgetContents(array_keys($expired));
                $contents += \count($expired);
            } while ([] !== $expired);

            $receptions += $this->store->deleteBefore($source->name, $now->modify(\sprintf('-%d seconds', max($source->receptionRetention, $source->contentRetention))));
        }

        return ['contents' => $contents, 'receptions' => $receptions];
    }
}
