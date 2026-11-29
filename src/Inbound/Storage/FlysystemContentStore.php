<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Storage;

use League\Flysystem\FilesystemOperator;

/**
 * @internal
 */
final readonly class FlysystemContentStore implements ContentStoreInterface
{
    public function __construct(
        private FilesystemOperator $filesystem,
    ) {
    }

    public function write(string $path, mixed $content): void
    {
        if (\is_string($content)) {
            $this->filesystem->write($path, $content);

            return;
        }

        $this->filesystem->writeStream($path, $content);
    }

    public function readStream(string $path)
    {
        return $this->filesystem->readStream($path);
    }

    public function delete(string $path): void
    {
        $this->filesystem->delete($path);
    }
}
