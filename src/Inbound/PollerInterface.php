<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
interface PollerInterface
{
    public function poll(Source $source, int $limit): PollResult;
}
