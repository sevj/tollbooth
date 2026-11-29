<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail;

use Tollbooth\Inbound\Mail\Imap\ImapClient;

/**
 * @internal
 */
interface MailboxConnectorInterface
{
    /**
     * An authenticated client, with the folder selected.
     */
    public function open(string $dsn, string $folder): ImapClient;
}
