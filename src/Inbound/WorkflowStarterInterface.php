<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
interface WorkflowStarterInterface
{
    /**
     * @return string|null the reference of what was started ("fluxx:run:…"), when there is one to follow
     */
    public function start(string $workflow, Reception $reception): ?string;
}
