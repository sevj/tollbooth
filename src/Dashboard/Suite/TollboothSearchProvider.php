<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Psr\Clock\ClockInterface;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Search\SearchProviderInterface;
use Switchyard\Kit\Search\SearchQuery;
use Switchyard\Kit\Search\SearchResult;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Models\ModelCatalogFactory;
use Tollbooth\Monitoring\CallReaderInterface;

/**
 * Endpoints by path, name or operation id, models by name, API keys by name or public id, and the
 * other consumers seen in the last 24 hours. A key's secret is never compared.
 *
 * @internal
 */
final readonly class TollboothSearchProvider implements SearchProviderInterface
{
    public function __construct(
        private DashboardAccess $access,
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?ApiKeyProviderInterface $keys = null,
        private ?CallReaderInterface $calls = null,
        private ?ModelCatalogFactory $models = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function search(SearchQuery $query): iterable
    {
        $needle = mb_strtolower(trim($query->text));
        $first = $this->groups->names()[0] ?? null;
        if ('' === $needle || null === $first || $query->limit < 1 || !$this->access->can('view')) {
            return;
        }

        $several = \count($this->groups->names()) > 1;
        $type = $this->trans('type.endpoints');
        $endpoints = [];
        foreach ($this->groups->names() as $group) {
            foreach ($this->groups->endpoints($group) as $endpoint) {
                $path = $this->groups->publicPath($endpoint);
                $rank = self::rank($needle, $path, $endpoint->method.' '.$path, $endpoint->name, $endpoint->routeName());
                if (null !== $rank) {
                    $endpoints[] = [$rank, new SearchResult(
                        $type,
                        $endpoint->method.' '.$path,
                        $this->urls->generate(Routes::ENDPOINT, ['group' => $group, 'name' => $endpoint->name]),
                        $several ? $endpoint->name.' · '.$group : $endpoint->name,
                        null === $endpoint->deprecation ? null : Tone::Warning,
                    )];
                }
            }
        }
        yield from self::best($endpoints, $query->limit);

        if (null !== $this->models && !$query->expired()) {
            $type = $this->trans('type.models');
            $models = [];
            foreach ($this->groups->names() as $group) {
                foreach ($this->models->catalog($group)?->all() ?? [] as $model) {
                    $rank = self::rank($needle, $model->name);
                    if (null !== $rank) {
                        $models[] = [$rank, new SearchResult(
                            $type,
                            $model->name,
                            $this->urls->generate(Routes::MODEL, ['group' => $group, 'model' => $model->name]),
                            $several ? $model->kind.' · '.$group : $model->kind,
                        )];
                    }
                }
            }
            yield from self::best($models, $query->limit);
        }

        $known = [];
        if ($this->keys instanceof ListableApiKeyProviderInterface && !$query->expired()) {
            $type = $this->trans('type.keys');
            $now = $this->now();
            $keys = [];
            foreach ($this->keys->all() as $key) {
                $known[$key->id] = true;
                $rank = self::rank($needle, $key->name, $key->id);
                if (null !== $rank) {
                    $keys[] = [$rank, new SearchResult(
                        $type,
                        $key->name,
                        $this->urls->generate(Routes::CONSUMER, ['group' => $first, 'consumer' => $key->id]),
                        $this->trans('key', ['%id%' => \sprintf('tb_%s_%s', $key->test ? 'test' : 'live', $key->id), '%plan%' => $key->plan ?? '–']),
                        $key->isExpired($now) ? Tone::Off : null,
                    )];
                }
            }
            yield from self::best($keys, $query->limit);
        }

        if (null !== $this->calls && !$query->expired()) {
            $type = $this->trans('type.consumers');
            $now = $this->now()->getTimestamp();
            $consumers = [];
            foreach ($this->calls->totals($now - 86400, $now + 60, 'consumer') as $stats) {
                if (isset($known[$stats->key]) || str_starts_with($stats->key, 'ip:')) {
                    continue;
                }
                $rank = self::rank($needle, $stats->label, $stats->key);
                if (null !== $rank) {
                    $consumers[] = [$rank, new SearchResult(
                        $type,
                        $stats->label,
                        $this->urls->generate(Routes::CONSUMER, ['group' => $first, 'consumer' => $stats->key]),
                        $this->trans('calls', ['%count%' => $stats->calls]),
                    )];
                }
            }
            yield from self::best($consumers, $query->limit);
        }
    }

    public static function rank(string $needle, string ...$haystacks): ?int
    {
        $best = null;
        foreach ($haystacks as $haystack) {
            $position = mb_strpos(mb_strtolower($haystack), $needle);
            if (false !== $position) {
                $rank = 0 === $position ? 0 : 1;
                $best = null === $best ? $rank : min($best, $rank);
            }
        }

        return $best;
    }

    /**
     * @param list<array{int, SearchResult}> $candidates
     *
     * @return list<SearchResult>
     */
    private static function best(array $candidates, int $limit): array
    {
        usort($candidates, static fn (array $a, array $b): int => [$a[0], mb_strlen($a[1]->label), $a[1]->label] <=> [$b[0], mb_strlen($b[1]->label), $b[1]->label]);

        return array_column(\array_slice($candidates, 0, $limit), 1);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans('dashboard.suite.search.'.$key, $parameters, 'tollbooth');
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
