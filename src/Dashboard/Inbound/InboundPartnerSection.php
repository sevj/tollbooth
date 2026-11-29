<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Switchyard\Contracts\Partner\PartnerFact;
use Switchyard\Contracts\Partner\PartnerIssue;
use Switchyard\Contracts\Partner\PartnerSection;
use Switchyard\Contracts\Partner\PartnerSectionProviderInterface;
use Switchyard\Contracts\Partner\PartnerTone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Inbound\SourceRegistry;

/**
 * Tollbooth's "Inbound" section on the suite's partner page: the partner's sources, worst first.
 *
 * @internal
 */
final readonly class InboundPartnerSection implements PartnerSectionProviderInterface
{
    public function __construct(
        private SourceRegistry $sources,
        private InboundBoard $board,
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function partnerKeys(): iterable
    {
        return array_values(array_unique(array_map(static fn ($source): string => $source->partner, array_values($this->sources->all()))));
    }

    public function section(string $partnerKey): ?PartnerSection
    {
        $group = $this->groups->names()[0] ?? null;
        $rows = array_values(array_filter($this->board->rows(), static fn (array $row): bool => $row['source']->partner === $partnerKey));
        if ([] === $rows || null === $group) {
            return null;
        }

        $tones = [];
        $issues = [];
        $received = 0;
        $replay = 0;
        $last = null;
        $names = [];
        foreach ($rows as $row) {
            $url = $this->urls->generate(Routes::INBOUND_SOURCE, ['group' => $group, 'source' => $row['source']->name]);
            $tones[] = match ($row['health']->status) {
                HealthStatus::Critical => PartnerTone::Critical,
                HealthStatus::Warning => PartnerTone::Warning,
                HealthStatus::Ok => PartnerTone::Ok,
            };
            foreach ($row['findings'] as $finding) {
                if (HealthStatus::Ok !== $finding['status']) {
                    $issues[] = new PartnerIssue(
                        $row['source']->name.' · '.$this->trans('dashboard.inbound.finding.'.$finding['key'], $finding['parameters'], $finding['text']),
                        HealthStatus::Critical === $finding['status'] ? PartnerTone::Critical : PartnerTone::Warning,
                        $url,
                    );
                }
            }
            $received += $row['received'];
            $replay += ($row['counts']['failed'] ?? 0) + ($row['counts']['quarantined'] ?? 0);
            if (null !== $row['last'] && (null === $last || $row['last'] > $last)) {
                $last = $row['last'];
            }
            $names[] = $row['source']->name.' ('.$this->trans('dashboard.inbound.channel.'.$row['source']->channel->value, [], $row['source']->channel->value).')';
        }

        $facts = [
            new PartnerFact($this->trans('dashboard.inbound.sources', [], 'Sources'), implode(', ', $names)),
            new PartnerFact($this->trans('dashboard.inbound.stat.received', [], 'Received in 24 h'), (string) $received),
            new PartnerFact($this->trans('dashboard.inbound.col.last', [], 'Last received'), null === $last ? $this->trans('dashboard.inbound.never', [], 'never') : $last->format('Y-m-d H:i')),
        ];
        if ($replay > 0) {
            $facts[] = new PartnerFact($this->trans('dashboard.inbound.stat.replay', [], 'To replay'), (string) $replay, $this->urls->generate(Routes::INBOUND_RECEPTIONS, ['group' => $group, 'state' => 'replay']));
        }

        return new PartnerSection(
            $this->trans('dashboard.inbound.title', [], 'Inbound'),
            PartnerTone::worst($tones),
            $facts,
            $issues,
            1 === \count($rows) ? $this->urls->generate(Routes::INBOUND_SOURCE, ['group' => $group, 'source' => $rows[0]['source']->name]) : $this->urls->generate(Routes::INBOUND, ['group' => $group]),
        );
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters, string $fallback): string
    {
        $text = $this->translator?->trans($key, $parameters, 'tollbooth');

        return null === $text || $text === $key ? $fallback : $text;
    }
}
