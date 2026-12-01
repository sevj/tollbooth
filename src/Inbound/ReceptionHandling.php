<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Switchyard\Contracts\Failure\RetryLaterFailure;
use Tollbooth\Inbound\Outcome\OutcomePublisher;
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
        private ?OutcomePublisher $outcomes = null,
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
        // A held reception goes on only once the resume task takes it back (or an operator replays it): a message
        // left from an earlier dispatch must not handle it before its time, nor twice.
        if (!$replay && ReceptionState::Held === $reception->state) {
            return $reception;
        }
        if ($replay && !$reception->state->canReplay()) {
            throw new \LogicException(\sprintf('Reception %s is %s and cannot be replayed.', $reception->id, $reception->state->value));
        }

        $source = $this->sources->get($reception->source);
        if ($source->pull) {
            // Nothing runs here for a pull source: a replay puts the reception back in the queue of the next run.
            if (!$replay) {
                return $reception;
            }
            $this->store->recordAttempt(new Attempt($reception->id, $this->now(), 0, ReceptionState::Received, null, true, $operator));
            $waiting = new Reception(
                $reception->id, $reception->source, $reception->channel, ReceptionState::Received, $reception->receivedAt, $reception->externalId,
                $reception->fingerprint, $reception->size, $reception->contentType, $reception->contentPath, $reception->metadata,
                $reception->verification, null, $reception->attempts, $reception->handledAt, $reception->duplicateOf, $reception->started,
            );
            $this->store->save($waiting);

            return $waiting;
        }
        $startedAt = $this->now();
        $started = hrtime(true);
        $failure = null;
        $launched = $reception->started;
        $metadata = $reception->metadata;
        try {
            [$run, $outcomes] = $this->run($source, $reception);
            $launched = $run ?? $launched;
            if (null !== $outcomes) {
                $metadata['outcomes'] = (string) $outcomes;
            }
            $state = ReceptionState::Handled;
            $error = null;
        } catch (UnreadableReception $exception) {
            $state = ReceptionState::Quarantined;
            $error = $exception->getMessage();
        } catch (\Throwable $exception) {
            $state = ReceptionState::Failed;
            $error = $exception::class.': '.$exception->getMessage();
            $failure = $exception;

            $retryLater = self::retryLater($exception);
            if (null !== $retryLater) {
                $now = $this->now();
                // Kept by the resume task, which takes a held reception back to "received": the wait goes on counting.
                $heldSince = $reception->heldSince ?? $now;
                $heldReason = $retryLater->reason();
                $failure = null;
                if ($retryLater->retryAt() > $heldSince->modify(\sprintf('+%d seconds', $source->maxHold))) {
                    // Not rethrown: Messenger's retry would hold it again, for another max_hold.
                    $error = \sprintf('Told to wait until %s, beyond the max_hold of its source (held since %s): %s', $retryLater->retryAt()->format(\DATE_ATOM), $heldSince->format(\DATE_ATOM), $heldReason);
                } else {
                    $state = ReceptionState::Held;
                    $error = $heldReason;
                    $heldUntil = max($retryLater->retryAt(), $now->modify('+1 second'));
                }
            }
        }

        $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);
        $this->store->recordAttempt(new Attempt($reception->id, $startedAt, $durationMs, $state, $error, $replay, $operator));
        $held = ReceptionState::Held === $state;
        $updated = new Reception(
            $reception->id, $reception->source, $reception->channel, $state, $reception->receivedAt, $reception->externalId,
            $reception->fingerprint, $reception->size, $reception->contentType, $reception->contentPath, $metadata,
            $reception->verification, $held ? null : $error, $reception->attempts + 1,
            ReceptionState::Handled === $state ? $this->now() : $reception->handledAt, $reception->duplicateOf, $launched,
            heldUntil: $held ? ($heldUntil ?? null) : null,
            heldSince: $held ? ($heldSince ?? null) : null,
            heldReason: $held ? ($heldReason ?? null) : null,
        );
        $this->store->save($updated);
        $this->signals?->emit($updated);

        if (null !== $failure && $rethrow) {
            throw $failure;
        }

        return $updated;
    }

    /**
     * The "not now, at that time" in a handling failure (switchyard-contracts' RetryLaterFailure, such as a Fluxx run
     * already running on the same object), the throwable or one of its previous. No match without the contracts.
     */
    private static function retryLater(\Throwable $throwable): ?RetryLaterFailure
    {
        for ($cause = $throwable; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof RetryLaterFailure) {
                return $cause;
            }
        }

        return null;
    }

    /**
     * Ends a pull reception its consumer read: handled (its outcomes published) or failed with $error, as a
     * handler run would. $consumer is the work that read it, kept as the attempt's operator and as what it
     * started.
     */
    public function settle(Reception $reception, bool $handled, ?string $error, string $consumer): Reception
    {
        $source = $this->sources->get($reception->source);
        $state = $handled ? ReceptionState::Handled : ReceptionState::Failed;
        $metadata = $reception->metadata;
        if ($handled && null !== $source->outcomes) {
            try {
                if (null === $this->outcomes) {
                    throw new \LogicException(\sprintf('Source "%s" publishes outcomes: install sevj/switchyard-contracts ^1.3.', $source->name));
                }
                $metadata['outcomes'] = (string) $this->outcomes->publish($source, $reception, new ReceptionContent($this->contents, $reception->contentPath));
            } catch (\Throwable $exception) {
                $state = ReceptionState::Failed;
                $error = $exception::class.': '.$exception->getMessage();
            }
        }

        $this->store->recordAttempt(new Attempt($reception->id, $this->now(), 0, $state, $error, false, $consumer));
        $settled = new Reception(
            $reception->id, $reception->source, $reception->channel, $state, $reception->receivedAt, $reception->externalId,
            $reception->fingerprint, $reception->size, $reception->contentType, $reception->contentPath, $metadata,
            $reception->verification, ReceptionState::Handled === $state ? null : $error, $reception->attempts + 1,
            ReceptionState::Handled === $state ? $this->now() : $reception->handledAt, $reception->duplicateOf, $consumer,
        );
        $this->store->save($settled);
        $this->signals?->emit($settled);

        return $settled;
    }

    /**
     * @return array{?string, ?int} the reference of the workflow run started, if any, and how many outcomes were dispatched
     */
    private function run(Source $source, Reception $reception): array
    {
        $content = new ReceptionContent($this->contents, $reception->contentPath);
        $run = $this->process($source, $reception, $content);
        if (null === $source->outcomes) {
            return [$run, null];
        }
        if (null === $this->outcomes) {
            throw new \LogicException(\sprintf('Source "%s" publishes outcomes: install sevj/switchyard-contracts ^1.3.', $source->name));
        }

        return [$run, $this->outcomes->publish($source, $reception, $content)];
    }

    private function process(Source $source, Reception $reception, ReceptionContent $content): ?string
    {
        if (null !== $source->workflow) {
            if (null === $this->workflows) {
                throw new \LogicException(\sprintf('Source "%s" starts the workflow "%s", but no workflow product is installed: install Fluxx and switchyard-contracts.', $source->name, $source->workflow));
            }

            return $this->workflows->start($source->workflow, $reception);
        }

        if (null === $source->handler) {
            if (null !== $source->outcomes) {
                return null;
            }

            throw new \LogicException(\sprintf('Source "%s" has neither a handler nor a workflow.', $source->name));
        }
        $handler = $this->handlers->get($source->handler);
        if (!$handler instanceof InboundHandlerInterface) {
            throw new \LogicException(\sprintf('The handler of source "%s" must implement %s.', $source->name, InboundHandlerInterface::class));
        }
        $handler->handle($reception, $content);

        return null;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
