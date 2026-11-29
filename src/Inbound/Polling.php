<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * @internal
 */
final readonly class Polling
{
    /**
     * @param array<string, PollerInterface> $pollers poller per channel value
     */
    public function __construct(
        private SourceRegistry $sources,
        private array $pollers,
        private ReceptionStoreInterface $store,
        private ?LockFactory $locks = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    /**
     * @return array<string, PollResult>
     */
    public function pollAll(int $limit = 100): array
    {
        $results = [];
        foreach ($this->sources->all() as $source) {
            if ($source->isPolled()) {
                $results[$source->name] = $this->poll($source->name, $limit);
            }
        }

        return $results;
    }

    public function poll(string $name, int $limit = 100): PollResult
    {
        $source = $this->sources->get($name);
        $poller = $this->pollers[$source->channel->value] ?? null;
        if (!$source->isPolled() || null === $poller) {
            throw new \InvalidArgumentException(\sprintf('Source "%s" is a %s source: it is not polled.', $name, $source->channel->value));
        }

        $lock = $this->locks?->createLock('tollbooth.inbound.poll.'.$name, 900);
        if (null !== $lock && !$lock->acquire()) {
            return new PollResult(skipped: true);
        }

        try {
            try {
                $result = $poller->poll($source, $limit);
            } catch (\Throwable $exception) {
                $result = new PollResult(error: $exception::class.': '.$exception->getMessage());
            }
            $this->store->recordPoll(new PollState($name, $this->clock?->now() ?? new \DateTimeImmutable(), $result->found, $result->received, $result->error));

            return $result;
        } finally {
            $lock?->release();
        }
    }
}
