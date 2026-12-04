<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Contracts\Service\ResetInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Monitoring\CallBatchInterface;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;

/**
 * The receptions and API calls the suite's pages name, as a cause or a link: those a page gives first are read
 * together, and kept until the end of the request.
 *
 * @internal
 */
final class ReferencedObjects implements ResetInterface
{
    /** @var array<string, Reception|null> */
    private array $receptions = [];
    /** @var array<string, CallRecord|null> */
    private array $calls = [];

    public function __construct(
        private readonly ?ReceptionStoreInterface $receptionStore = null,
        private readonly ?CallReaderInterface $callReader = null,
    ) {
    }

    /**
     * @param list<ObjectReference> $references those of other products are ignored
     */
    public function preload(array $references): void
    {
        $ids = ['reception' => [], 'call' => []];
        foreach ($references as $reference) {
            if ('tollbooth' === $reference->product && isset($ids[$reference->type])) {
                $ids[$reference->type][$reference->id] = true;
            }
        }

        $receptions = array_map(strval(...), array_keys(array_diff_key($ids['reception'], $this->receptions)));
        if ([] !== $receptions && null !== $this->receptionStore) {
            $this->receptions += $this->receptionStore->getEach($receptions) + array_fill_keys($receptions, null);
        }
        $calls = array_map(strval(...), array_keys(array_diff_key($ids['call'], $this->calls)));
        if ([] !== $calls && $this->callReader instanceof CallBatchInterface) {
            $this->calls += $this->callReader->findEach($calls) + array_fill_keys($calls, null);
        }
    }

    public function reception(string $id): ?Reception
    {
        return \array_key_exists($id, $this->receptions) ? $this->receptions[$id] : $this->receptionStore?->get($id);
    }

    public function call(string $id): ?CallRecord
    {
        return \array_key_exists($id, $this->calls) ? $this->calls[$id] : $this->callReader?->find($id);
    }

    public function reset(): void
    {
        $this->receptions = [];
        $this->calls = [];
    }
}
