<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Contracts\Correlation\SectionCard;
use Switchyard\Contracts\Correlation\SectionCell;
use Switchyard\Contracts\Correlation\SectionColumn;
use Switchyard\Contracts\Correlation\SectionFact;
use Switchyard\Contracts\Correlation\SectionRow;
use Switchyard\Contracts\Correlation\SectionTable;
use Switchyard\Contracts\Digest\DigestPeriod;
use Switchyard\Contracts\Digest\DigestSection;
use Switchyard\Contracts\Digest\DigestSectionProviderInterface;
use Switchyard\Contracts\Digest\DigestSectionType;
use Switchyard\Contracts\Reference\Tone;
use Switchyard\Ui\Twig\Format;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Metadata\EndpointMetadata;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Traffic\TrafficReader;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\Stats;

/**
 * Tollbooth's section of the suite's digests: the calls the APIs served over the period, the endpoints that failed,
 * the deprecated ones still called and the consumers refused for their quota.
 */
final readonly class TollboothDigestSections implements DigestSectionProviderInterface
{
    public const string API = 'tollbooth.api';
    private const int ROWS = 10;
    private const int CARDS = 5;

    public function __construct(
        private GroupCatalog $groups,
        private CallReaderInterface $calls,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function digestSectionTypes(): array
    {
        return [new DigestSectionType(self::API, 'dashboard.suite.digest.api', 'tollbooth', 'dashboard.suite.digest.api_description')];
    }

    public function digestSection(string $type, DigestPeriod $period, string $locale): ?DigestSection
    {
        if (self::API !== $type) {
            return null;
        }

        $from = $period->from->getTimestamp();
        $to = $period->to->getTimestamp();
        $endpoints = $this->known($this->calls->totals($from, $to, 'endpoint'));
        if ([] === $endpoints) {
            return null;
        }
        $total = TrafficReader::sum(array_column($endpoints, 'stats'));
        $t = fn (string $key, array $parameters = []): string => $this->translator->trans('dashboard.suite.digest.'.$key, $parameters, 'tollbooth', $locale);

        usort($endpoints, static fn (array $a, array $b): int => [$b['stats']->serverErrors, $b['stats']->clientErrors, $b['stats']->calls] <=> [$a['stats']->serverErrors, $a['stats']->clientErrors, $a['stats']->calls]);
        $rows = [];
        foreach (\array_slice($endpoints, 0, self::ROWS) as ['group' => $group, 'endpoint' => $endpoint, 'stats' => $stats]) {
            $tone = $stats->serverErrors > 0 ? Tone::Bad : ($stats->clientErrors > 0 ? Tone::Warning : Tone::Neutral);
            $p95 = $stats->percentile(0.95);
            $rows[] = new SectionRow([
                new SectionCell($endpoint->method.' '.$this->groups->publicPath($endpoint), $this->url(Routes::ENDPOINT, ['group' => $group, 'name' => $endpoint->name])),
                new SectionCell(Format::number($stats->calls)),
                new SectionCell(Format::number($stats->serverErrors), tone: $stats->serverErrors > 0 ? Tone::Bad : Tone::Neutral),
                new SectionCell(Format::number($stats->clientErrors)),
                new SectionCell(null === $p95 ? '—' : Format::number((int) round($p95)).' ms'),
            ], $tone);
        }

        $cards = [];
        foreach ($endpoints as ['endpoint' => $endpoint, 'stats' => $stats]) {
            if (null !== $endpoint->deprecation && $stats->calls > 0) {
                $sunset = $endpoint->deprecation['sunset'];
                $cards[] = new SectionCard(
                    $t('deprecated', ['%endpoint%' => $endpoint->method.' '.$this->groups->publicPath($endpoint)]),
                    null === $sunset ? $t('no_sunset') : $t('sunset', ['%date%' => (new \DateTimeImmutable('@'.$sunset))->setTimezone(new \DateTimeZone($period->timezone))->format('Y-m-d')]),
                    [new SectionFact($t('calls'), Format::number($stats->calls))],
                    tone: null !== $sunset && $sunset < $to + 30 * 86400 ? Tone::Bad : Tone::Warning,
                );
            }
        }
        $throttled = array_values(array_filter($this->calls->totals($from, $to, 'consumer'), static fn (Stats $stats): bool => $stats->throttled > 0));
        usort($throttled, static fn (Stats $a, Stats $b): int => $b->throttled <=> $a->throttled);
        foreach ($throttled as $stats) {
            $cards[] = new SectionCard(
                $t('quota', ['%consumer%' => $stats->label]),
                $t('quota_detail', ['%count%' => $stats->throttled, '%calls%' => Format::number($stats->calls)]),
                tone: Tone::Warning,
            );
        }

        $p95 = $total->percentile(0.95);
        $facts = [
            new SectionFact($t('calls'), Format::number($total->calls)),
            new SectionFact($t('server_errors'), Format::number($total->serverErrors), $total->serverErrors > 0 ? Tone::Bad : Tone::Ok),
            new SectionFact($t('client_errors'), Format::number($total->clientErrors), $total->clientErrors > 0 ? Tone::Warning : Tone::Neutral),
        ];
        if ($total->throttled > 0) {
            $facts[] = new SectionFact($t('throttled'), Format::number($total->throttled), Tone::Warning);
        }
        if (null !== $p95) {
            $facts[] = new SectionFact($t('p95'), Format::number((int) round($p95)).' ms');
        }
        $group = $endpoints[0]['group'];

        return new DigestSection(
            title: $t('api'),
            tone: match (true) {
                $total->serverErrors > 0 => Tone::Bad,
                $total->throttled > 0 || [] !== $cards => Tone::Warning,
                default => Tone::Ok,
            },
            count: \count($endpoints),
            facts: $facts,
            cards: \array_slice($cards, 0, self::CARDS),
            table: new SectionTable([
                new SectionColumn($t('col.endpoint')),
                new SectionColumn($t('col.calls'), true),
                new SectionColumn($t('col.server_errors'), true),
                new SectionColumn($t('col.client_errors'), true),
                new SectionColumn($t('col.p95'), true),
            ], $rows),
            url: $this->url(Routes::ENDPOINTS, ['group' => $group, 'sort' => 'errors']),
            urlLabel: \count($endpoints) > self::ROWS ? $t('more_endpoints', ['%count%' => \count($endpoints) - self::ROWS]) : $t('all_endpoints'),
        );
    }

    /**
     * The endpoints still declared that were called during the period, with their API.
     *
     * @param list<Stats> $totals
     *
     * @return list<array{group: string, endpoint: EndpointMetadata, stats: Stats}>
     */
    private function known(array $totals): array
    {
        $byRoute = [];
        foreach ($this->groups->names() as $group) {
            foreach ($this->groups->endpoints($group) as $endpoint) {
                $byRoute[$endpoint->routeName()] = [$group, $endpoint];
            }
        }

        $known = [];
        foreach ($totals as $stats) {
            if ($stats->calls > 0 && isset($byRoute[$stats->key])) {
                [$group, $endpoint] = $byRoute[$stats->key];
                $known[] = ['group' => $group, 'endpoint' => $endpoint, 'stats' => $stats];
            }
        }

        return $known;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters = []): ?string
    {
        try {
            return $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return null;
        }
    }
}
