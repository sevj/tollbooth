<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Switchyard\Kit\Correlation\CausedObjects;
use Tollbooth\Dashboard\Requests\StartedObjects;
use Tollbooth\Monitoring\CallRecord;

final class StartedObjectsTest extends TestCase
{
    public function testEveryProviderIsAskedAndEachReferenceGoesThroughTheResolvers(): void
    {
        $asked = [];
        $fluxx = self::provider(static function (ObjectReference $cause) use (&$asked): array {
            $asked[] = (string) $cause;

            return [new ObjectReference('fluxx', 'run', 'r2'), new ObjectReference('fluxx', 'run', 'r1')];
        });
        $headway = self::provider(static fn (): array => [new ObjectReference('fluxx', 'run', 'r1'), new ObjectReference('headway', 'execution', 'e1')]);
        $failing = self::provider(static fn (): array => throw new \RuntimeException('down'));
        $resolver = new class implements ObjectReferenceResolverInterface {
            public function resolve(ObjectReference $reference): ?ResolvedReference
            {
                return 'fluxx' === $reference->product ? new ResolvedReference($reference, '/fluxx/runs/'.$reference->id, 'fluxx run '.$reference->id) : null;
            }
        };
        $broken = new class implements ObjectReferenceResolverInterface {
            public function resolve(ObjectReference $reference): ?ResolvedReference
            {
                throw new \RuntimeException('broken');
            }
        };

        $started = (new StartedObjects(new CausedObjects([$failing, $fluxx, $headway], [$broken, $resolver])))->of(self::call());

        self::assertSame(['tollbooth:call:019aa1b2c3d4e5f60718293a4b'], $asked);
        self::assertSame([
            ['reference' => 'fluxx:run:r2', 'label' => 'r2', 'url' => '/fluxx/runs/r2'],
            ['reference' => 'fluxx:run:r1', 'label' => 'r1', 'url' => '/fluxx/runs/r1'],
            ['reference' => 'headway:execution:e1', 'label' => 'headway:execution:e1', 'url' => null],
        ], $started);
    }

    public function testNoProviderMeansNothingStarted(): void
    {
        self::assertSame([], (new StartedObjects())->of(self::call()));
    }

    /**
     * @param \Closure(ObjectReference): list<ObjectReference> $answer
     */
    private static function provider(\Closure $answer): CausedObjectsProviderInterface
    {
        return new readonly class($answer) implements CausedObjectsProviderInterface {
            /**
             * @param \Closure(ObjectReference): list<ObjectReference> $answer
             */
            public function __construct(private \Closure $answer)
            {
            }

            public function causedBy(ObjectReference $cause, int $limit = 20): array
            {
                return ($this->answer)($cause);
            }
        };
    }

    private static function call(): CallRecord
    {
        return new CallRecord('019aa1b2c3d4e5f60718293a4b', 1795615325000, 'tollbooth_get_thing', 'default', 'GET', '/api/things/1', 200, 5.0, 'acme', 'Acme', 'api_key');
    }
}
