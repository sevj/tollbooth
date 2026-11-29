<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail;

use Tollbooth\Inbound\Mail\Imap\ImapClient;
use Tollbooth\Inbound\Mail\Imap\ImapException;
use Tollbooth\Inbound\Mail\Imap\StreamTransport;

/**
 * Reads "imaps://user:password@host:993" (TLS) or "imap://user:password@host:143" (plain, for local
 * test servers only); "?verify_peer=0" accepts a self-signed certificate.
 *
 * @internal
 */
final readonly class ImapConnector implements MailboxConnectorInterface
{
    public function __construct(
        private float $timeout = 30.0,
    ) {
    }

    public function open(string $dsn, string $folder): ImapClient
    {
        $parts = parse_url($dsn);
        if (false === $parts || !isset($parts['scheme'], $parts['host'], $parts['user']) || !\in_array($parts['scheme'], ['imap', 'imaps'], true)) {
            throw new ImapException('The mailbox DSN must look like imaps://user:password@host:993.');
        }
        parse_str($parts['query'] ?? '', $query);
        $tls = 'imaps' === $parts['scheme'];

        $client = new ImapClient(new StreamTransport(
            $parts['host'],
            $parts['port'] ?? ($tls ? 993 : 143),
            $tls,
            $this->timeout,
            '0' !== ($query['verify_peer'] ?? '1'),
        ));
        $client->login(rawurldecode($parts['user']), rawurldecode($parts['pass'] ?? ''));
        $client->select($folder);

        return $client;
    }
}
