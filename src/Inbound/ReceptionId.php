<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
final class ReceptionId
{
    public static function generate(\DateTimeImmutable $now): string
    {
        return \sprintf('%011x', (int) $now->format('Uv')).substr(bin2hex(random_bytes(8)), 0, 15);
    }
}
