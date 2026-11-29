<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Outcome;

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Outcome\OutcomeKind;
use Switchyard\Contracts\Outcome\OutcomeStatus;
use Switchyard\Contracts\Reference\ObjectReference;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\Source;
use Tollbooth\Inbound\UnreadableReception;

/**
 * Turns a reception of a source with `outcomes` into DeferredOutcome events, dispatched through the host's
 * event dispatcher: the outbound product (Signalbox) attaches them to its sends; nobody listens otherwise.
 *
 * @internal
 */
final readonly class OutcomePublisher
{
    public function __construct(
        private ContainerInterface $readers,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * @return int how many outcomes were dispatched
     */
    public function publish(Source $source, Reception $reception, ReceptionContent $content): int
    {
        if (null === $source->outcomes) {
            return 0;
        }

        $draft = new OutcomeDraft(
            $source->partner,
            $this->reference($source->outcomes['reference'], $reception, $content),
            null === $source->outcomes['kind'] ? null : OutcomeKind::from($source->outcomes['kind']),
            new ObjectReference('tollbooth', 'reception', $reception->id),
        );

        if (null === $source->outcomes['reader']) {
            if (null === $draft->reference) {
                return 0;
            }
            $outcomes = [$draft->outcome(OutcomeStatus::from($source->outcomes['status']), occurredAt: $reception->receivedAt)];
        } else {
            $reader = $this->readers->get($source->outcomes['reader']);
            if (!$reader instanceof OutcomeReaderInterface) {
                throw new \LogicException(\sprintf('The outcome reader of source "%s" must implement %s.', $source->name, OutcomeReaderInterface::class));
            }
            $outcomes = $reader->read($reception, $content, $draft);
        }

        $count = 0;
        foreach ($outcomes as $outcome) {
            $this->events->dispatch($outcome);
            ++$count;
        }

        return $count;
    }

    private function reference(?string $where, Reception $reception, ReceptionContent $content): ?string
    {
        if (null === $where) {
            return null;
        }

        if (str_starts_with($where, 'json:')) {
            try {
                $value = json_decode($content->contents(), true, 64, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new UnreadableReception('The reception is not JSON, so its outcome reference cannot be read: '.$exception->getMessage(), 0, $exception);
            }
            foreach (explode('.', substr($where, 5)) as $key) {
                if (!\is_array($value) || !\array_key_exists($key, $value)) {
                    return null;
                }
                $value = $value[$key];
            }

            return \is_scalar($value) && '' !== trim((string) $value) ? trim((string) $value, " \t<>") : null;
        }

        $name = $reception->metadata['name'] ?? (isset($reception->metadata['path']) ? basename($reception->metadata['path']) : ($reception->metadata['subject'] ?? null));
        if (null === $name || 1 !== preg_match($where, $name, $match)) {
            return null;
        }
        $reference = $match['reference'] ?? $match[1] ?? $match[0];

        return '' === $reference ? null : $reference;
    }
}
