<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Doctrine;

/**
 * What the store read about the sources, for one request: the suite's health, the yard plan's activity and a
 * dashboard each ask about every source, often the same things. A write forgets it, and so do a few seconds,
 * for the workers that live long and read what another process writes.
 *
 * @internal
 */
final class SourceReadings
{
    private const int MAX_AGE = 5;

    /** @var array<string, mixed> */
    private array $values = [];

    private int $readAt = 0;

    /**
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    public function get(string $key, \Closure $read): mixed
    {
        if (time() - $this->readAt > self::MAX_AGE) {
            $this->values = [];
            $this->readAt = time();
        }
        if (!\array_key_exists($key, $this->values)) {
            $this->values[$key] = $read();
        }

        /** @var T */
        return $this->values[$key];
    }

    public function forget(): void
    {
        $this->values = [];
    }
}
