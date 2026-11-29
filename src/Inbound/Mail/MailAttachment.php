<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail;

final readonly class MailAttachment
{
    public function __construct(
        public string $filename,
        public string $contentType,
        public string $content,
    ) {
    }
}
