<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Tollbooth\Inbound\Mail\Imap\ImapClient;
use Tollbooth\Inbound\Mail\MailboxConnectorInterface;

final class FakeMailboxConnector implements MailboxConnectorInterface
{
    public function open(string $dsn, string $folder): ImapClient
    {
        $client = new ImapClient(new FakeImapServer());
        $client->login((string) parse_url($dsn, \PHP_URL_USER), (string) parse_url($dsn, \PHP_URL_PASS));
        $client->select($folder);

        return $client;
    }
}
