<?php

declare(strict_types=1);

namespace Tollbooth\Monitoring;

/**
 * Optional, next to CallReaderInterface: the calls a page names, read together.
 *
 * @internal
 */
interface CallBatchInterface
{
    /**
     * @param list<string> $ids
     *
     * @return array<string, CallRecord> by id, the unknown ones left out
     */
    public function findEach(array $ids): array;
}
