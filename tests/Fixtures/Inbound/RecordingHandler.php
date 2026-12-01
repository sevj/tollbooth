<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Switchyard\Contracts\Failure\RetryLaterFailure;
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

    /** What the handling says when it must wait, as a Fluxx lock conflict does: thrown, wrapped, while set. */
    public static ?RetryLaterFailure $retryLater = null;

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $body = $content->contents();
        if (str_contains($body, 'unreadable')) {
            throw new UnreadableReception('The partner sent garbage.');
        }
        if (null !== self::$retryLater) {
            throw new \RuntimeException('Could not start the workflow.', 0, self::$retryLater);
        }
        if (self::$failing) {
            throw new \RuntimeException('The warehouse is down.');
        }
        self::$handled[] = ['id' => $reception->id, 'source' => $reception->source, 'content' => $body];
    }
}
