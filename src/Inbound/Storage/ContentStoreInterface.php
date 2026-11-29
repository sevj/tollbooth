<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Storage;

/**
 * @internal
 */
interface ContentStoreInterface
{
    /**
     * @param resource|string $content
     */
    public function write(string $path, mixed $content): void;

    /**
     * @return resource
     */
    public function readStream(string $path);

    public function delete(string $path): void;
}
