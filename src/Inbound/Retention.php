<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
final class Retention
{
    public static function seconds(string $duration): int
    {
        if (1 !== preg_match('/^\s*(\d+)\s*(second|minute|hour|day|week)s?\s*$/i', $duration, $match)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a duration: write it like "30 days" or "12 hours".', $duration));
        }

        return (int) $match[1] * match (strtolower($match[2])) {
            'second' => 1,
            'minute' => 60,
            'hour' => 3600,
            'day' => 86400,
            default => 604800,
        };
    }
}
