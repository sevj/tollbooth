<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Tollbooth\Inbound\Storage\ContentStoreInterface;
use Tollbooth\Inbound\Suite\InboundSignals;

/**
 * @internal
 */
final readonly class ReceptionHandling
{
    public function __construct(
        private ReceptionStoreInterface $store,
        private SourceRegistry $sources,
        private ContentStoreInterface $contents,
        private ContainerInterface $handlers,
        private ?WorkflowStarterInterface $workflows = null,
        private ?ClockInterface $clock = null,
        private ?InboundSignals $signals = null,
    ) {
    }

    /**
     * @param bool $rethrow true under Messenger, so its retry strategy applies to handler failures
     */
    public function handle(string $receptionId, bool $replay = false, ?string $operator = null, bool $rethrow = false): ?Reception
    {
        $reception = $this->store->get($receptionId);
        if (null === $reception || !$this->sources->has($reception->source)) {
            return null;
        }
        if (\in_array($reception->state, [ReceptionState::Duplicate, ReceptionState::Rejected], true)) {
            return $reception;
        }
        if (!$replay && ReceptionState::Handled === $reception->state) {
            return $reception;
        }
        if ($replay && !$reception->state->canReplay()) {
            throw new \LogicException(\sprintf('Reception %s is %s and cannot be replayed.', $reception->id, $reception->state->value));
        }

        $source = $this->sources->get($reception->source);
        $startedAt = $this->now();
        $started = hrtime(true);
        $failure = null;
        $launched = $reception->started;
        try {
            $launched = $this->run($source, $reception) ?? $launched;
            $state = ReceptionState::Handled;
            $error = null;
        } catch (UnreadableReception $exception) {
            $state = ReceptionState::Quarantined;
            $error = $exception->getMessage();
        } catch (\Throwable $exception) {
            $state = ReceptionState::Failed;
            $error = $exception::class.': '.$exception->getMessage();
            $failure = $exception;
        }

        $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);
        $this->store->recordAttempt(new Attempt($reception->id, $startedAt, $durationMs, $state, $error, $replay, $operator));
        $updated = new Reception(
            $reception->id, $reception->source, $reception->channel, $state, $reception->receivedAt, $reception->externalId,
            $reception->fingerprint, $reception->size, $reception->contentType, $reception->contentPath, $reception->metadata,
            $reception->verification, $error, $reception->attempts + 1,
            ReceptionState::Handled === $state ? $this->now() : $reception->handledAt, $reception->duplicateOf, $launched,
        );
        $this->store->save($updated);
        $this->signals?->emit($updated);

        if (null !== $failure && $rethrow) {
            throw $failure;
        }

        return $updated;
    }

    /**
     * @return string|null the reference of the workflow run started, if any
     */
    private function run(Source $source, Reception $reception): ?string
    {
        if (null !== $source->workflow) {
            if (null === $this->workflows) {
                throw new \LogicException(\sprintf('Source "%s" starts the workflow "%s", but no workflow product is installed: install Fluxx and switchyard-contracts.', $source->name, $source->workflow));
            }

            return $this->workflows->start($source->workflow, $reception);
        }

        if (null === $source->handler) {
            throw new \LogicException(\sprintf('Source "%s" has neither a handler nor a workflow.', $source->name));
        }
        $handler = $this->handlers->get($source->handler);
        if (!$handler instanceof InboundHandlerInterface) {
            throw new \LogicException(\sprintf('The handler of source "%s" must implement %s.', $source->name, InboundHandlerInterface::class));
        }
        $handler->handle($reception, new ReceptionContent($this->contents, $reception->contentPath));

        return null;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
