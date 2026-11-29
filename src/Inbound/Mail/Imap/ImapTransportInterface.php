<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail\Imap;

/**
 * @internal
 */
interface ImapTransportInterface
{
    public function write(string $data): void;

    /**
     * One line, without its CRLF.
     */
    public function readLine(): string;

    public function read(int $length): string;

    public function close(): void;
}
