<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Fixtures\Inbound;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Schedule\SchedulableTarget;
use Switchyard\Contracts\Schedule\SchedulableTargetProviderInterface;
use Switchyard\Contracts\Schedule\TargetStatus;

final class FakeWorkflowTargets implements SchedulableTargetProviderInterface
{
    /**
     * @var list<array{target: string, parameters: array<string, string|int|bool|null>, cause: string}>
     */
    public static array $started = [];

    public function targets(): array
    {
        return [new SchedulableTarget('fluxx.workflow.orders_import', 'Orders import')];
    }

    public function start(string $targetId, array $parameters, ObjectReference $cause): ObjectReference
    {
        self::$started[] = ['target' => $targetId, 'parameters' => $parameters, 'cause' => (string) $cause];

        return new ObjectReference('fluxx', 'run', 'run-'.\count(self::$started));
    }

    public function status(ObjectReference $started): TargetStatus
    {
        return TargetStatus::Running;
    }
}
