<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Psr\Clock\ClockInterface;
use Switchyard\Kit\Activity\ActivityEntry;
use Switchyard\Kit\Activity\ActivityProviderInterface;
use Switchyard\Kit\Navigation\Tone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\Changes\ContractChanges;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;

/**
 * What Tollbooth keeps a date for: keys issued and expired, contract snapshots recorded. Rotations and
 * revocations leave no trace to read back, so they are not part of it.
 *
 * @internal
 */
final readonly class TollboothActivityProvider implements ActivityProviderInterface
{
    private const int MAX_RELEASES = 8;

    public function __construct(
        private DashboardAccess $access,
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?ApiKeyProviderInterface $keys = null,
        private ?ContractChanges $changes = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function product(): string
    {
        return 'tollbooth';
    }

    public function recent(int $limit): iterable
    {
        $group = $this->groups->names()[0] ?? null;
        if (null === $group || $limit < 1 || !$this->access->can('view')) {
            return [];
        }

        $now = $this->now();
        $entries = [];
        if ($this->keys instanceof ListableApiKeyProviderInterface) {
            foreach ($this->keys->all() as $key) {
                $url = $this->urls->generate(Routes::CONSUMER, ['group' => $group, 'consumer' => $key->id]);
                if (null !== $key->createdAt && $key->createdAt <= $now) {
                    $entries[] = new ActivityEntry($key->createdAt, $this->trans('key_created', ['%name%' => $key->name]), null, $url);
                }
                if (null !== $key->expiresAt && $key->isExpired($now)) {
                    $entries[] = new ActivityEntry($key->expiresAt, $this->trans('key_expired', ['%name%' => $key->name]), Tone::Warning, $url);
                }
            }
        }

        foreach ($this->changes?->releases(null, min($limit, self::MAX_RELEASES)) ?? [] as $release) {
            $at = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $release['createdAt']);
            if (false === $at) {
                continue;
            }
            $breaking = $release['breaking'] ?? 0;
            $entries[] = new ActivityEntry(
                $at,
                $this->trans(null === $release['breaking'] ? 'snapshot_first' : 'snapshot', ['%version%' => $release['version'], '%count%' => $breaking]),
                $breaking > 0 ? Tone::Bad : null,
                $this->urls->generate(Routes::CHANGES, ['group' => $group]),
            );
        }

        usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => $b->at <=> $a->at);

        return \array_slice($entries, 0, $limit);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, array $parameters): string
    {
        return $this->translator->trans('dashboard.suite.activity.'.$key, $parameters, 'tollbooth');
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
