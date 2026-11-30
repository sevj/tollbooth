<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;

/**
 * A webhook declared on its handler rather than in the configuration. Its source is "refund_events".
 */
#[Webhook(
    '/hooks/refunds',
    partner: 'bank',
    verify: ['type' => 'hmac', 'header' => 'X-Refund-Signature', 'secret' => '%tollbooth_test.refund_secret%'],
    eventId: 'id',
    expect: '2 hours',
)]
final class RefundEventsHandler implements InboundHandlerInterface
{
    /**
     * @var list<array{source: string, content: string}>
     */
    public static array $handled = [];

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        self::$handled[] = ['source' => $reception->source, 'content' => $content->contents()];
    }
}
