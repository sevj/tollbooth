<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Tollbooth\Inbound\Mail\Imap\ImapTransportInterface;

final class FakeImapServer implements ImapTransportInterface
{
    /**
     * @var array<string, array<int, array{raw: string, seen: bool}>>
     */
    public static array $folders = ['INBOX' => []];

    public static int $nextUid = 1;

    /**
     * @var list<string>
     */
    public static array $log = [];

    public static bool $move = true;

    /**
     * @var list<string>
     */
    private array $output = ["* OK fake IMAP ready\r\n"];

    private string $buffer = '';

    private string $selected = 'INBOX';

    public static function reset(): void
    {
        self::$folders = ['INBOX' => []];
        self::$nextUid = 1;
        self::$log = [];
        self::$move = true;
    }

    public static function deliver(string $raw, string $folder = 'INBOX'): int
    {
        $uid = self::$nextUid++;
        self::$folders[$folder][$uid] = ['raw' => $raw, 'seen' => false];

        return $uid;
    }

    public function write(string $data): void
    {
        [$tag, $command] = explode(' ', rtrim($data, "\r\n"), 2);
        self::$log[] = str_starts_with($command, 'LOGIN') ? 'LOGIN' : $command;
        $ok = $tag.' OK done';

        if (str_starts_with($command, 'LOGIN')) {
            $this->output[] = str_contains($command, '"wrong"') ? $tag." NO [AUTHENTICATIONFAILED] invalid credentials\r\n" : $ok."\r\n";

            return;
        }
        if (1 === preg_match('/^SELECT "(.+)"$/', $command, $match)) {
            $this->selected = $match[1];
            $this->output[] = '* '.\count(self::$folders[$this->selected] ?? [])." EXISTS\r\n";
            $this->output[] = $ok."\r\n";

            return;
        }
        if ('CAPABILITY' === $command) {
            $this->output[] = '* CAPABILITY IMAP4rev1 UIDPLUS'.(self::$move ? ' MOVE' : '')."\r\n";
            $this->output[] = $ok."\r\n";

            return;
        }
        if (1 === preg_match('/^UID SEARCH (ALL|UNSEEN)$/', $command, $match)) {
            $uids = array_keys(array_filter(self::$folders[$this->selected] ?? [], static fn (array $message): bool => 'ALL' === $match[1] || !$message['seen']));
            $this->output[] = '* SEARCH'.('' === implode(' ', $uids) ? '' : ' '.implode(' ', $uids))."\r\n";
            $this->output[] = $ok."\r\n";

            return;
        }
        if (1 === preg_match('/^UID FETCH (\d+) \(BODY\.PEEK\[\]\)$/', $command, $match)) {
            $raw = self::$folders[$this->selected][(int) $match[1]]['raw'];
            $this->output[] = \sprintf("* 1 FETCH (UID %d BODY[] {%d}\r\n", $match[1], \strlen($raw));
            $this->output[] = $raw;
            $this->output[] = ")\r\n";
            $this->output[] = $ok."\r\n";

            return;
        }
        if (1 === preg_match('/^UID (MOVE|COPY) (\d+) "(.+)"$/', $command, $match)) {
            if (!isset(self::$folders[$match[3]])) {
                $this->output[] = $tag." NO [TRYCREATE] no such folder\r\n";

                return;
            }
            self::$folders[$match[3]][(int) $match[2]] = self::$folders[$this->selected][(int) $match[2]];
            if ('MOVE' === $match[1]) {
                unset(self::$folders[$this->selected][(int) $match[2]]);
            }
            $this->output[] = $ok."\r\n";

            return;
        }
        if (1 === preg_match('/^CREATE "(.+)"$/', $command, $match)) {
            self::$folders[$match[1]] ??= [];
            $this->output[] = $ok."\r\n";

            return;
        }
        if (1 === preg_match('/^UID STORE (\d+) \+FLAGS\.SILENT \(\\\\(Seen|Deleted)\)$/', $command, $match)) {
            if ('Seen' === $match[2]) {
                self::$folders[$this->selected][(int) $match[1]]['seen'] = true;
            } else {
                unset(self::$folders[$this->selected][(int) $match[1]]);
            }
            $this->output[] = $ok."\r\n";

            return;
        }
        $this->output[] = $ok."\r\n";
    }

    public function readLine(): string
    {
        $this->fill();
        $end = strpos($this->buffer, "\r\n");
        if (false === $end) {
            throw new \LogicException('The fake IMAP server has nothing more to say.');
        }
        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 2);

        return $line;
    }

    public function read(int $length): string
    {
        $this->fill();
        $data = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $data;
    }

    public function close(): void
    {
    }

    private function fill(): void
    {
        $this->buffer .= implode('', $this->output);
        $this->output = [];
    }
}
