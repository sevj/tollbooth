<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail\Imap;

/**
 * The few IMAP4rev1 commands the inbound module needs (RFC 3501, MOVE from RFC 6851).
 *
 * @internal
 */
final class ImapClient
{
    private int $tag = 0;

    /**
     * @var list<string>|null
     */
    private ?array $capabilities = null;

    public function __construct(
        private readonly ImapTransportInterface $transport,
    ) {
        $greeting = $this->transport->readLine();
        if (!str_starts_with($greeting, '* OK') && !str_starts_with($greeting, '* PREAUTH')) {
            throw new ImapException('Unexpected IMAP greeting: '.$greeting);
        }
    }

    public function login(string $user, string $password): void
    {
        $this->command('LOGIN '.self::quote($user).' '.self::quote($password), 'LOGIN ***');
        $this->capabilities = null;
    }

    public function select(string $folder): void
    {
        $this->command('SELECT '.self::quote($folder));
    }

    /**
     * @return list<int>
     */
    public function search(bool $unseenOnly): array
    {
        $uids = [];
        foreach ($this->command('UID SEARCH '.($unseenOnly ? 'UNSEEN' : 'ALL')) as [$line]) {
            if (str_starts_with($line, '* SEARCH')) {
                foreach (preg_split('/\s+/', trim(substr($line, 8))) ?: [] as $uid) {
                    if (ctype_digit($uid)) {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }
        sort($uids);

        return $uids;
    }

    public function fetch(int $uid): string
    {
        foreach ($this->command(\sprintf('UID FETCH %d (BODY.PEEK[])', $uid)) as [$line, $literals]) {
            if (1 === preg_match('/^\* \d+ FETCH /', $line) && [] !== $literals) {
                return $literals[0];
            }
        }

        throw new ImapException(\sprintf('The IMAP server returned no message for UID %d.', $uid));
    }

    public function move(int $uid, string $folder): void
    {
        if (\in_array('MOVE', $this->capabilities(), true)) {
            try {
                $this->command(\sprintf('UID MOVE %d %s', $uid, self::quote($folder)));
            } catch (ImapException $exception) {
                if (!str_contains($exception->getMessage(), 'TRYCREATE')) {
                    throw $exception;
                }
                $this->command('CREATE '.self::quote($folder));
                $this->command(\sprintf('UID MOVE %d %s', $uid, self::quote($folder)));
            }

            return;
        }

        try {
            $this->command(\sprintf('UID COPY %d %s', $uid, self::quote($folder)));
        } catch (ImapException $exception) {
            if (!str_contains($exception->getMessage(), 'TRYCREATE')) {
                throw $exception;
            }
            $this->command('CREATE '.self::quote($folder));
            $this->command(\sprintf('UID COPY %d %s', $uid, self::quote($folder)));
        }
        $this->delete($uid);
    }

    public function markSeen(int $uid): void
    {
        $this->command(\sprintf('UID STORE %d +FLAGS.SILENT (\Seen)', $uid));
    }

    public function delete(int $uid): void
    {
        $this->command(\sprintf('UID STORE %d +FLAGS.SILENT (\Deleted)', $uid));
        $this->command(\in_array('UIDPLUS', $this->capabilities(), true) ? 'UID EXPUNGE '.$uid : 'EXPUNGE');
    }

    public function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (ImapException) {
        } finally {
            $this->transport->close();
        }
    }

    /**
     * @return list<string>
     */
    private function capabilities(): array
    {
        if (null === $this->capabilities) {
            $capabilities = [];
            foreach ($this->command('CAPABILITY') as [$line]) {
                if (str_starts_with($line, '* CAPABILITY ')) {
                    $capabilities = [...$capabilities, ...explode(' ', strtoupper(substr($line, 13)))];
                }
            }
            $this->capabilities = $capabilities;
        }

        return $this->capabilities;
    }

    /**
     * @return list<array{0: string, 1: list<string>}> the untagged responses, with their literals
     */
    private function command(string $command, ?string $shown = null): array
    {
        $tag = 'T'.++$this->tag;
        $this->transport->write($tag.' '.$command."\r\n");

        $responses = [];
        while (true) {
            $line = $this->transport->readLine();
            $literals = [];
            while (1 === preg_match('/\{(\d+)\}$/', $line, $match)) {
                $literals[] = $this->transport->read((int) $match[1]);
                $line .= $this->transport->readLine();
            }

            if (str_starts_with($line, $tag.' ')) {
                $status = substr($line, \strlen($tag) + 1);
                if (!str_starts_with($status, 'OK')) {
                    throw new ImapException(\sprintf('%s: %s', $shown ?? $command, $status));
                }

                return $responses;
            }
            $responses[] = [$line, $literals];
        }
    }

    private static function quote(string $value): string
    {
        return '"'.addcslashes($value, '"\\').'"';
    }
}
