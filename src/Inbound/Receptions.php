<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Tollbooth\Inbound\Storage\ContentStoreInterface;

/**
 * Reads a reception and its content, for a Fluxx workflow a source started: its run has the parameter
 * "reception" (`$context->metadata()['parameters']['reception']`).
 */
final readonly class Receptions
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private ContentStoreInterface $contents,
    ) {
    }

    public function get(string $id): ?Reception
    {
        return $this->store->get($id);
    }

    public function content(Reception $reception): ReceptionContent
    {
        return new ReceptionContent($this->contents, $reception->contentPath);
    }
}
