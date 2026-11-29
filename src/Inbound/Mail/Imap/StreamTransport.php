<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail\Imap;

/**
 * @internal
 */
final class StreamTransport implements ImapTransportInterface
{
    /**
     * @var resource
     */
    private $stream;

    public function __construct(string $host, int $port, bool $tls, float $timeout = 30.0, bool $verifyPeer = true)
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => $verifyPeer, 'verify_peer_name' => $verifyPeer, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $stream = @stream_socket_client(($tls ? 'tls://' : 'tcp://').$host.':'.$port, $code, $message, $timeout, \STREAM_CLIENT_CONNECT, $context);
        if (false === $stream) {
            throw new ImapException(\sprintf('Could not connect to %s:%d: %s', $host, $port, '' === $message ? 'error '.$code : $message));
        }
        stream_set_timeout($stream, (int) ceil($timeout));
        $this->stream = $stream;
    }

    public function write(string $data): void
    {
        if (false === fwrite($this->stream, $data)) {
            throw new ImapException('The IMAP server closed the connection.');
        }
    }

    public function readLine(): string
    {
        $line = fgets($this->stream);
        if (false === $line) {
            throw new ImapException(stream_get_meta_data($this->stream)['timed_out'] ? 'The IMAP server did not answer in time.' : 'The IMAP server closed the connection.');
        }

        return rtrim($line, "\r\n");
    }

    public function read(int $length): string
    {
        $data = '';
        while (\strlen($data) < $length) {
            $chunk = fread($this->stream, max(1, min(65536, $length - \strlen($data))));
            if (false === $chunk || ('' === $chunk && feof($this->stream))) {
                throw new ImapException('The IMAP server closed the connection in the middle of a message.');
            }
            $data .= $chunk;
        }

        return $data;
    }

    public function close(): void
    {
        fclose($this->stream);
    }
}
