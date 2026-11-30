<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Auth\ApiKey\ManageableApiKeyProviderInterface;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\Consumers\ConsumerInsights;
use Tollbooth\Dashboard\Consumers\ConsumerRow;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Shell;
use Twig\Environment;

/**
 * @internal
 */
final readonly class ConsumersController
{
    public const array FILTERS = ['all', 'near', 'throttled', 'idle'];

    public function __construct(
        private ConsumerDirectory $directory,
        private ConsumerInsights $insights,
        private GroupCatalog $groups,
        private Shell $shell,
        private Environment $twig,
        private TranslatorInterface $translator,
        private ?ManageableApiKeyProviderInterface $keys = null,
    ) {
    }

    public function list(Request $request): Response
    {
        $group = $this->api($request);
        $show = $request->query->getString('show', 'all');
        $show = \in_array($show, self::FILTERS, true) ? $show : 'all';
        $rows = $this->directory->rows($group);
        $active = \count(array_filter($rows, static fn (ConsumerRow $row): bool => !$row->idle()));
        $shown = array_values(array_filter($rows, static fn (ConsumerRow $row): bool => match ($show) {
            'near' => $row->nearLimit(),
            'throttled' => $row->throttled(),
            'idle' => $row->idle(),
            default => true,
        }));

        return new Response($this->twig->render('@TollboothDashboard/consumers.html.twig', [
            ...$this->shell->context(null, 'consumers'),
            'api' => $group,
            'apis' => $this->groups->names(),
            'rows' => $shown,
            'total' => \count($rows),
            'active' => $active,
            'keys' => $this->directory->keyCount(),
            'plans' => $this->directory->plans(),
            'flow' => $this->insights->flow($group, $this->translator->trans('dashboard.consumers.others', [], 'tollbooth')),
            'show' => $show,
            'filters' => self::FILTERS,
            'can_create' => null !== $this->keys,
            'revoked' => $request->query->get('revoked'),
        ]), headers: ['Cache-Control' => 'no-store']);
    }

    public function page(Request $request, string $consumer): Response
    {
        $group = $this->api($request);
        $page = $this->insights->page($group, $consumer) ?? throw new NotFoundHttpException(\sprintf('No consumer "%s".', $consumer));
        // The calls of a consumer are listed per API: the one asked for, else the API of its busiest endpoint.
        $requests = $group;
        foreach ($page->endpoints as $used) {
            $requests ??= $used['endpoint']?->group;
        }

        return new Response($this->twig->render('@TollboothDashboard/consumer.html.twig', [
            ...$this->shell->context(null, 'consumers'),
            'api' => $group,
            'requests_api' => $requests ?? $this->groups->names()[0] ?? null,
            'page' => $page,
            'consumer' => $page->consumer,
            'limits' => $this->directory->limitsOf($page->consumer->plan),
            'manageable' => null !== $page->consumer->key && ($this->keys?->manages($page->consumer->key->id) ?? false),
            'stored' => null !== $this->keys,
            'plans' => array_column($this->directory->plans(), 'name'),
            'apis' => $this->groups->names(),
        ]), headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * The API the traffic is narrowed to (?api=), or null for every API. An unknown API is a 404.
     */
    private function api(Request $request): ?string
    {
        $group = $request->query->getString('api');
        if ('' === $group) {
            return null;
        }
        if (!$this->groups->has($group)) {
            throw new NotFoundHttpException(\sprintf('No API "%s".', $group));
        }

        return $group;
    }
}
