<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Psr\Clock\ClockInterface;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Summary\ProductSummary;
use Switchyard\Kit\Summary\ProductSummaryProviderInterface;
use Switchyard\Kit\Summary\SummaryFigure;
use Switchyard\Kit\Summary\SummaryLine;
use Switchyard\Ui\Twig\Format;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Auth\ApiKey\ApiKey;
use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\Changes\ContractChanges;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Map\Thresholds;
use Tollbooth\Dashboard\Traffic\TrafficReader;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\Stats;

/**
 * The Tollbooth card of the suite's home page: today's traffic and keys, then breaking changes,
 * failing endpoints and keys about to expire.
 *
 * @internal
 */
final readonly class TollboothSummaryProvider implements ProductSummaryProviderInterface
{
    private const int LINES = 3;

    public function __construct(
        private DashboardAccess $access,
        private GroupCatalog $groups,
        private Thresholds $thresholds,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?CallReaderInterface $calls = null,
        private ?ApiKeyProviderInterface $keys = null,
        private ?ContractChanges $changes = null,
        private int $keyExpiryDays = 14,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function summary(): ProductSummary
    {
        $group = $this->groups->names()[0] ?? null;
        if (!$this->access->can('view')) {
            return new ProductSummary();
        }

        $now = $this->now();
        $endpoints = null === $this->calls ? null : $this->calls->totals(ConsumerDirectory::startOfDay($now->getTimestamp()), $now->getTimestamp() + 60, 'endpoint');
        $keys = $this->keys instanceof ListableApiKeyProviderInterface ? array_values([...$this->keys->all()]) : null;

        return new ProductSummary(
            $this->figures($group, $endpoints, $keys, $now),
            \array_slice([...$this->breaking(), ...$this->failing($endpoints ?? []), ...$this->expiring($keys ?? [], $now)], 0, self::LINES),
        );
    }

    /**
     * Everything about the APIs that needs someone, worst first: breaking changes, failing endpoints, keys
     * about to expire. The suite's home page shows the first lines; Tollbooth's home page shows them all.
     *
     * @return list<SummaryLine>
     */
    public function attention(): array
    {
        if (!$this->access->can('view')) {
            return [];
        }
        $now = $this->now();
        $endpoints = null === $this->calls ? [] : $this->calls->totals(ConsumerDirectory::startOfDay($now->getTimestamp()), $now->getTimestamp() + 60, 'endpoint');
        $keys = $this->keys instanceof ListableApiKeyProviderInterface ? array_values([...$this->keys->all()]) : [];

        return [...$this->breaking(), ...$this->failing($endpoints), ...$this->expiring($keys, $now)];
    }

    /**
     * @param list<Stats>|null  $endpoints
     * @param list<ApiKey>|null $keys
     *
     * @return list<SummaryFigure>
     */
    private function figures(?string $group, ?array $endpoints, ?array $keys, \DateTimeImmutable $now): array
    {
        $figures = [];
        // Without any API (an application that only receives files, webhooks or mail), only the keys have figures.
        if (null !== $group && null !== $endpoints) {
            $total = TrafficReader::sum($endpoints);
            $requests = $this->urls->generate(Routes::REQUESTS, ['group' => $group]);
            $figures[] = new SummaryFigure($this->trans('requests_today'), Format::number($total->calls), null, $requests);
            $figures[] = new SummaryFigure(
                $this->trans('error_rate'),
                0 === $total->calls ? '–' : Format::percent($total->errorRate(), 1),
                $this->thresholds->failing($total) ? Tone::Bad : null,
                $this->urls->generate(Routes::ENDPOINTS, ['group' => $group, 'sort' => 'errors']),
            );
        } elseif (null !== $group) {
            $count = array_sum(array_map(fn (string $name): int => \count($this->groups->endpoints($name)), $this->groups->names()));
            $figures[] = new SummaryFigure($this->trans('endpoints'), Format::number($count), null, $this->urls->generate(Routes::ENDPOINTS, ['group' => $group]));
        }

        if (null !== $keys) {
            $active = \count(array_filter($keys, static fn (ApiKey $key): bool => !$key->isExpired($now)));
            $figures[] = new SummaryFigure($this->trans('api_keys'), Format::number($active), null, $this->urls->generate(Routes::CONSUMERS));
        }

        return $figures;
    }

    /**
     * @return list<SummaryLine>
     */
    private function breaking(): array
    {
        if (null === $this->changes || null === ($version = $this->changes->versions()[0] ?? null)) {
            return [];
        }

        $lines = [];
        foreach ($this->groups->names() as $group) {
            $count = $this->changes->breaking($group);
            if ($count > 0) {
                $lines[] = new SummaryLine(
                    $this->trans(1 === \count($this->groups->names()) ? 'breaking' : 'breaking_in', ['%count%' => $count, '%version%' => $version, '%group%' => $group]),
                    Tone::Bad,
                    $this->urls->generate(Routes::CHANGES, ['group' => $group]),
                );
            }
        }

        return $lines;
    }

    /**
     * @param list<Stats> $endpoints
     *
     * @return list<SummaryLine>
     */
    private function failing(array $endpoints): array
    {
        $failing = array_values(array_filter($endpoints, $this->thresholds->failing(...)));
        usort($failing, static fn (Stats $a, Stats $b): int => $b->errorRate() <=> $a->errorRate());

        $lines = [];
        foreach ($failing as $stats) {
            $group = $this->groups->has($stats->label) ? $stats->label : null;
            $endpoint = null;
            foreach (null === $group ? [] : $this->groups->endpoints($group) as $candidate) {
                if ($candidate->routeName() === $stats->key) {
                    $endpoint = $candidate;
                }
            }
            if (null === $group || null === $endpoint) {
                continue;
            }

            $lines[] = new SummaryLine(
                $this->trans('failing', ['%endpoint%' => $endpoint->method.' '.$this->groups->publicPath($endpoint), '%rate%' => Format::percent($stats->errorRate(), 1)]),
                Tone::Bad,
                $this->urls->generate(Routes::ENDPOINT, ['group' => $group, 'name' => $endpoint->name]),
            );
        }

        return $lines;
    }

    /**
     * @param list<ApiKey> $keys
     *
     * @return list<SummaryLine>
     */
    private function expiring(array $keys, \DateTimeImmutable $now): array
    {
        $limit = $now->modify(\sprintf('+%d days', $this->keyExpiryDays));
        $expiring = array_values(array_filter($keys, static fn (ApiKey $key): bool => null !== $key->expiresAt && $key->expiresAt > $now && $key->expiresAt <= $limit));
        usort($expiring, static fn (ApiKey $a, ApiKey $b): int => $a->expiresAt <=> $b->expiresAt);

        return array_map(fn (ApiKey $key): SummaryLine => new SummaryLine(
            $this->trans('expiring', ['%name%' => $key->name]),
            Tone::Warning,
            $this->urls->generate(Routes::CONSUMER, ['consumer' => $key->id]),
            $key->expiresAt,
        ), $expiring);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans('dashboard.suite.summary.'.$key, $parameters, 'tollbooth');
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
