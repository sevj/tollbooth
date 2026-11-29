<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

final class Mails
{
    public static function priceList(string $messageId = 'pl-2026-11@supplier.example', string $from = 'Ventes <Sales@Supplier.example>', string $csv = "sku;price\nA1;9.90\n"): string
    {
        $attachment = chunk_split(base64_encode($csv), 76, "\r\n");

        return <<<MAIL
            Return-Path: <sales@supplier.example>
            From: {$from}
            To: prices@us.test
            Subject: =?UTF-8?Q?Price_list_de_d=C3=A9cembre?=
            Date: Sat, 28 Nov 2026 07:58:12 +0100
            Message-ID: <{$messageId}>
            MIME-Version: 1.0
            Content-Type: multipart/mixed;
             boundary="outer-1"

            This is a multi-part message in MIME format.
            --outer-1
            Content-Type: multipart/alternative; boundary="inner-2"

            --inner-2
            Content-Type: text/plain; charset="utf-8"
            Content-Transfer-Encoding: quoted-printable

            Bonjour, voici les prix de d=C3=A9cembre.
            --inner-2
            Content-Type: text/html; charset="utf-8"

            <p>Bonjour</p>
            --inner-2--

            --outer-1
            Content-Type: text/csv; name="prices.csv"
            Content-Disposition: attachment; filename="prices.csv"
            Content-Transfer-Encoding: base64

            {$attachment}
            --outer-1
            Content-Type: application/pdf
            Content-Disposition: attachment; filename*=UTF-8''conditions%20g%C3%A9n%C3%A9rales.pdf
            Content-Transfer-Encoding: base64

            JVBERi0xLjQK
            --outer-1--

            MAIL;
    }

    public static function plain(string $subject, string $messageId): string
    {
        return "From: customer@example.test\r\nSubject: {$subject}\r\nMessage-ID: <{$messageId}>\r\n\r\nMy parcel never came.\r\n";
    }
}
