<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Storage;

/**
 * Each content where its source keeps it: a path starting with "database:" in the database, any other in the
 * Flysystem storage. The prefix is in the path the reception keeps, so changing a source's `contents` does not lose
 * the contents it already kept.
 *
 * @internal
 */
final readonly class RoutedContentStore implements ContentStoreInterface
{
    public const string DATABASE_PREFIX = 'database:';

    public function __construct(
        private DatabaseContentStore $database,
        private ?ContentStoreInterface $files = null,
    ) {
    }

    public function write(string $path, mixed $content): void
    {
        $this->store($path)->write($path, $content);
    }

    public function readStream(string $path)
    {
        return $this->store($path)->readStream($path);
    }

    public function delete(string $path): void
    {
        $this->store($path)->delete($path);
    }

    private function store(string $path): ContentStoreInterface
    {
        if (str_starts_with($path, self::DATABASE_PREFIX)) {
            return $this->database;
        }

        return $this->files ?? throw new \LogicException(\sprintf('The inbound content "%s" is kept with Flysystem, which is not installed: run "composer require league/flysystem".', $path));
    }
}
