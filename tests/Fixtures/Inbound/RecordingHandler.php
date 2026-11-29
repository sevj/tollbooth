<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

final class RecordingHandler implements InboundHandlerInterface
{
    /**
     * @var list<array{id: string, source: string, content: string}>
     */
    public static array $handled = [];

    public static bool $failing = false;

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $body = $content->contents();
        if (str_contains($body, 'unreadable')) {
            throw new UnreadableReception('The partner sent garbage.');
        }
        if (self::$failing) {
            throw new \RuntimeException('The warehouse is down.');
        }
        self::$handled[] = ['id' => $reception->id, 'source' => $reception->source, 'content' => $body];
    }
}
