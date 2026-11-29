<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * Thrown by a handler when the content can't be read: the reception is quarantined, not retried.
 */
final class UnreadableReception extends \RuntimeException
{
}
