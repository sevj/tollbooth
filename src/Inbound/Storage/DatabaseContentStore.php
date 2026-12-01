<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Tollbooth\Inbound\Doctrine\InboundSchema;

/**
 * Raw contents in the database, for sources that receive small payloads (webhooks): kept with the receptions, backed
 * up and shared by every server with them. A content is read whole, so it is not meant for large files.
 *
 * @internal
 */
final readonly class DatabaseContentStore implements ContentStoreInterface
{
    private string $table;

    public function __construct(
        private Connection $connection,
        string $tablePrefix = 'tollbooth_',
    ) {
        $this->table = new InboundSchema($connection, $tablePrefix)->contents();
    }

    public function write(string $path, mixed $content): void
    {
        $bytes = \is_string($content) ? $content : (string) stream_get_contents($content);
        $this->connection->insert($this->table, ['path' => $path, 'content' => $bytes, 'size' => \strlen($bytes)], ['content' => ParameterType::LARGE_OBJECT]);
    }

    public function readStream(string $path)
    {
        $content = $this->connection->fetchOne(\sprintf('SELECT content FROM %s WHERE path = ?', $this->table), [$path]);
        if (false === $content || null === $content) {
            throw new \RuntimeException(\sprintf('No inbound content at "%s" in the database.', $path));
        }

        $stream = fopen('php://temp', 'r+');
        \assert(false !== $stream);
        // PostgreSQL's bytea comes back as a stream, other platforms as a string.
        $bytes = \is_resource($content) ? stream_get_contents($content) : $content;
        if (!\is_string($bytes)) {
            throw new \RuntimeException(\sprintf('The inbound content at "%s" could not be read.', $path));
        }
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        $this->connection->delete($this->table, ['path' => $path]);
    }
}
