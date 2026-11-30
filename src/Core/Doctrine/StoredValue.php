<?php

declare(strict_types=1);

namespace Tollbooth\Core\Doctrine;

/**
 * @internal
 */
final class StoredValue
{
    private const string FORMAT = 'Y-m-d H:i:s';

    public static function at(?\DateTimeInterface $date): ?string
    {
        return null === $date ? null : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }

    public static function time(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));
        }
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    public static function flag(mixed $value): bool
    {
        return \in_array($value, [true, 1, '1', 't', 'true'], true);
    }
}
