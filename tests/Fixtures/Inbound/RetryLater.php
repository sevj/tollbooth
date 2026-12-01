<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Switchyard\Contracts\Failure\RetryLaterFailure;

/**
 * "Not now, at that time", as Fluxx says it when another run holds the workflow's lock.
 */
final class RetryLater extends \RuntimeException implements RetryLaterFailure
{
    public function __construct(private readonly \DateTimeImmutable $retryAt, private readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function retryAt(): \DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function isBusinessFailure(): bool
    {
        return false;
    }
}
