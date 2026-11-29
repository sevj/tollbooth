<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

/**
 * @internal
 */
interface WorkflowStarterInterface
{
    public function start(string $workflow, Reception $reception): void;
}
