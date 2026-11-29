<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

enum Channel: string
{
    case Webhook = 'webhook';
    case Files = 'files';
    case Mailbox = 'mailbox';
}
