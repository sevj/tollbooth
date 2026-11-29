<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail;

use Tollbooth\Inbound\Mail\Imap\ImapClient;
use Tollbooth\Inbound\PollerInterface;
use Tollbooth\Inbound\PollResult;
use Tollbooth\Inbound\Receiver;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Inbound\Source;

/**
 * @internal
 */
final readonly class MailboxPoller implements PollerInterface
{
    public function __construct(
        private MailboxConnectorInterface $connector,
        private Receiver $receiver,
        private ReceptionStoreInterface $store,
    ) {
    }

    public function poll(Source $source, int $limit): PollResult
    {
        $client = $this->connector->open((string) $source->mailboxDsn, $source->folder);
        try {
            return $this->read($client, $source, $limit);
        } finally {
            $client->logout();
        }
    }

    private function read(ImapClient $client, Source $source, int $limit): PollResult
    {
        $found = 0;
        $received = 0;
        $duplicates = 0;
        foreach ($client->search('flag' === $source->afterAction) as $uid) {
            if ($received + $duplicates >= $limit) {
                break;
            }
            $raw = $client->fetch($uid);
            $message = MailMessage::parse($raw);
            if (!$this->accepts($source, $message)) {
                continue;
            }
            ++$found;
            $id = $message->messageId ?? \sprintf('%s/uid-%d/%s', $source->folder, $uid, hash('sha256', $raw));
            $metadata = [
                'from' => $message->from,
                'subject' => $message->subject,
                'message_id' => (string) $message->messageId,
                'date' => $message->date?->format('c') ?? '',
                'folder' => $source->folder,
            ];

            $receptions = [];
            if (null === $source->attachmentPattern) {
                $key = mb_substr($id, 0, 255);
                if (!('leave' === $source->afterAction && $this->store->knows($source->name, $key))) {
                    $receptions[] = $this->receiver->receive($source, $raw, $key, 'message/rfc822', $metadata);
                }
            } else {
                foreach ($message->attachments as $attachment) {
                    if (!fnmatch($source->attachmentPattern, $attachment->filename, \FNM_CASEFOLD)) {
                        continue;
                    }
                    $key = mb_substr($id.'#'.$attachment->filename, 0, 255);
                    if ('leave' === $source->afterAction && $this->store->knows($source->name, $key)) {
                        continue;
                    }
                    $receptions[] = $this->receiver->receive($source, $attachment->content, $key, $attachment->contentType, $metadata + ['name' => $attachment->filename]);
                }
            }

            foreach ($receptions as $reception) {
                ReceptionState::Duplicate === $reception->state ? ++$duplicates : ++$received;
            }
            if ([] !== $receptions || null === $source->attachmentPattern) {
                $this->after($client, $source, $uid);
            }
        }

        return new PollResult($found, $received, $duplicates);
    }

    private function accepts(Source $source, MailMessage $message): bool
    {
        if ([] !== $source->fromPatterns && [] === array_filter($source->fromPatterns, static fn (string $pattern): bool => fnmatch(strtolower($pattern), $message->from))) {
            return false;
        }

        return null === $source->subjectPattern || 1 === preg_match($source->subjectPattern, $message->subject);
    }

    private function after(ImapClient $client, Source $source, int $uid): void
    {
        match ($source->afterAction) {
            'move' => $client->move($uid, (string) $source->moveTo),
            'flag' => $client->markSeen($uid),
            'delete' => $client->delete($uid),
            default => null,
        };
    }
}
