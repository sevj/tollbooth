<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail;

/**
 * A received mail read from its raw source: its main headers and its attachments.
 */
final readonly class MailMessage
{
    /**
     * @param list<MailAttachment> $attachments
     */
    public function __construct(
        public ?string $messageId,
        public string $from,
        public string $subject,
        public ?\DateTimeImmutable $date,
        public array $attachments,
        public string $text = '',
    ) {
    }

    public static function parse(string $raw): self
    {
        [$headers, $body] = MimePart::split($raw);
        $attachments = [];
        $text = [];
        MimePart::walk($headers, $body, $attachments, $text);

        $date = null;
        if (isset($headers['date'])) {
            try {
                $date = new \DateTimeImmutable($headers['date']);
            } catch (\Exception) {
            }
        }
        $messageId = isset($headers['message-id']) ? trim($headers['message-id'], " \t<>") : null;

        return new self(
            '' === $messageId ? null : $messageId,
            self::address(MimePart::decodeHeader($headers['from'] ?? '')),
            MimePart::decodeHeader($headers['subject'] ?? ''),
            $date,
            $attachments,
            implode("\n", $text),
        );
    }

    private static function address(string $from): string
    {
        return 1 === preg_match('/<([^>]+)>/', $from, $match) ? strtolower(trim($match[1])) : strtolower(trim($from));
    }
}
