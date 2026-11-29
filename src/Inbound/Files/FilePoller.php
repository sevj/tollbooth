<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Files;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Tollbooth\Inbound\PollerInterface;
use Tollbooth\Inbound\PollResult;
use Tollbooth\Inbound\Receiver;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Source;

/**
 * @internal
 */
final readonly class FilePoller implements PollerInterface
{
    public function __construct(
        private ContainerInterface $storages,
        private Receiver $receiver,
        private ReceptionStoreInterface $store,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function poll(Source $source, int $limit): PollResult
    {
        $storage = $this->storages->get((string) $source->storage);
        if (!$storage instanceof FilesystemOperator) {
            throw new \LogicException(\sprintf('The storage of source "%s" must be a Flysystem FilesystemOperator.', $source->name));
        }

        $now = ($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp();
        $directory = trim((string) $source->path, '/');
        $found = 0;
        $received = 0;
        $duplicates = 0;
        $unstable = 0;
        foreach ($storage->listContents($directory, $source->recursive) as $item) {
            if (!$item instanceof FileAttributes || !fnmatch($source->pattern, basename($item->path()))) {
                continue;
            }
            ++$found;
            $modified = $item->lastModified() ?? $storage->lastModified($item->path());
            if ($now - $modified < $source->stableFor) {
                ++$unstable;
                continue;
            }
            $size = $item->fileSize() ?? $storage->fileSize($item->path());
            $key = mb_substr(\sprintf('%s@%d@%d', $item->path(), $size, $modified), 0, 255);
            if ('leave' === $source->afterAction && $this->store->knows($source->name, $key)) {
                continue;
            }
            if ($received + $duplicates >= $limit) {
                break;
            }

            $stream = $storage->readStream($item->path());
            try {
                $reception = $this->receiver->receive($source, $stream, $key, self::mimeType($item->path()), [
                    'path' => $item->path(),
                    'name' => basename($item->path()),
                    'size' => (string) $size,
                    'modified_at' => gmdate('c', $modified),
                ]);
            } finally {
                if (\is_resource($stream)) {
                    fclose($stream);
                }
            }
            ReceptionState::Duplicate === $reception->state ? ++$duplicates : ++$received;

            $this->after($storage, $source, $item->path(), $reception->id);
        }

        return new PollResult($found, $received, $duplicates, $unstable);
    }

    private function after(FilesystemOperator $storage, Source $source, string $path, string $receptionId): void
    {
        if ('delete' === $source->afterAction) {
            $storage->delete($path);

            return;
        }
        if ('move' !== $source->afterAction) {
            return;
        }

        $target = trim((string) $source->moveTo, '/').'/'.basename($path);
        if ($storage->fileExists($target)) {
            $target = trim((string) $source->moveTo, '/').'/'.$receptionId.'-'.basename($path);
        }
        $storage->move($path, $target);
    }

    private static function mimeType(string $path): ?string
    {
        return match (strtolower(pathinfo($path, \PATHINFO_EXTENSION))) {
            'csv' => 'text/csv',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'txt', 'ack' => 'text/plain',
            'zip' => 'application/zip',
            'pdf' => 'application/pdf',
            default => null,
        };
    }
}
