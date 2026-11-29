<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Tollbooth\Inbound\Storage\ContentStoreInterface;

/**
 * The raw content of a reception, read from the inbound storage on demand.
 */
final readonly class ReceptionContent
{
    public function __construct(
        private ContentStoreInterface $store,
        private ?string $path,
    ) {
    }

    /**
     * @return resource
     */
    public function stream()
    {
        if (null === $this->path) {
            throw new \LogicException('This reception kept no content.');
        }

        return $this->store->readStream($this->path);
    }

    public function contents(): string
    {
        $stream = $this->stream();
        try {
            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}
