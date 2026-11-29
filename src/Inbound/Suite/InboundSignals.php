<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Suite;

use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\AlertAttribute;
use Switchyard\Contracts\Signal\AlertType;
use Switchyard\Contracts\Signal\AlertTypeProviderInterface;
use Switchyard\Contracts\Signal\Severity;
use Switchyard\Contracts\Signal\SignalEvent;
use Switchyard\Contracts\Signal\SignalKind;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\SourceRegistry;

/**
 * Tells an alerting product (Flagman) each time a reception fails or is quarantined; nobody listens
 * otherwise. Missed expectations, refused bursts and stale polls reach it through the health checks.
 *
 * @internal
 */
final readonly class InboundSignals implements AlertTypeProviderInterface
{
    public const string FAILED = 'tollbooth.inbound.failed';
    public const string QUARANTINED = 'tollbooth.inbound.quarantined';

    public function __construct(
        private SourceRegistry $sources,
        private EventDispatcherInterface $events,
    ) {
    }

    public function alertTypes(): array
    {
        $attributes = [
            new AlertAttribute('source', 'dashboard.inbound.col.source', array_keys($this->sources->all())),
            new AlertAttribute('partner', 'dashboard.inbound.signal.partner', array_values(array_unique(array_map(static fn ($source): string => $source->partner, $this->sources->all())))),
            new AlertAttribute('channel', 'dashboard.inbound.col.channel', ['webhook', 'files', 'mailbox']),
        ];

        return [
            new AlertType(self::FAILED, SignalKind::Event, 'dashboard.inbound.signal.failed', 'tollbooth', $attributes, suggestedSeverity: Severity::Warning),
            new AlertType(self::QUARANTINED, SignalKind::Event, 'dashboard.inbound.signal.quarantined', 'tollbooth', $attributes, suggestedSeverity: Severity::Warning),
        ];
    }

    public function emit(Reception $reception): void
    {
        $type = match ($reception->state) {
            ReceptionState::Failed => self::FAILED,
            ReceptionState::Quarantined => self::QUARANTINED,
            default => null,
        };
        if (null === $type || !$this->sources->has($reception->source)) {
            return;
        }

        $source = $this->sources->get($reception->source);
        $this->events->dispatch(new SignalEvent(
            $type,
            new ObjectReference('tollbooth', 'source', $reception->source),
            \sprintf('%s from %s %s: %s', $reception->metadata['name'] ?? $reception->externalId ?? $reception->id, $source->partner, ReceptionState::Failed === $reception->state ? 'failed' : 'is quarantined', mb_substr((string) $reception->error, 0, 200)),
            ['source' => $reception->source, 'partner' => $source->partner, 'channel' => $reception->channel->value, 'reception' => $reception->id],
            new \DateTimeImmutable(),
        ));
    }
}
