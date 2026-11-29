<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Inbound;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tollbooth\Inbound\Mail\MailMessage;
use Tollbooth\Tests\Fixtures\Inbound\Mails;

final class MailMessageTest extends TestCase
{
    #[Test]
    public function aMultipartMailGivesItsHeadersTextAndAttachments(): void
    {
        $message = MailMessage::parse(str_replace("\n", "\r\n", Mails::priceList()));

        self::assertSame('pl-2026-11@supplier.example', $message->messageId);
        self::assertSame('sales@supplier.example', $message->from);
        self::assertSame('Price list de décembre', $message->subject);
        self::assertSame('2026-11-28T06:58:12+00:00', $message->date?->setTimezone(new \DateTimeZone('UTC'))->format('c'));
        self::assertSame('Bonjour, voici les prix de décembre.', trim($message->text));

        self::assertCount(2, $message->attachments);
        self::assertSame(['prices.csv', 'text/csv', "sku;price\nA1;9.90\n"], [$message->attachments[0]->filename, $message->attachments[0]->contentType, $message->attachments[0]->content]);
        self::assertSame('conditions générales.pdf', $message->attachments[1]->filename);
        self::assertSame("%PDF-1.4\n", $message->attachments[1]->content);
    }

    #[Test]
    public function aPlainMailHasNoAttachment(): void
    {
        $message = MailMessage::parse(Mails::plain('Where is my parcel?', 'q1@example.test'));

        self::assertSame([], $message->attachments);
        self::assertSame('customer@example.test', $message->from);
        self::assertSame("My parcel never came.\n", $message->text);
    }
}
