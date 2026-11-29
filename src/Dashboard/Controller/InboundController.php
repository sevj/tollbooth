<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Psr\Clock\ClockInterface;
use Switchyard\Ui\Form\FormGuard;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\Inbound\ContentPreview;
use Tollbooth\Dashboard\Inbound\InboundBoard;
use Tollbooth\Dashboard\Inbound\WebhookPipeline;
use Tollbooth\Dashboard\Requests\StartedObjects;
use Tollbooth\Dashboard\Shell;
use Tollbooth\Dashboard\Traffic\Range;
use Tollbooth\Dashboard\Traffic\TrafficPanel;
use Tollbooth\Dashboard\Traffic\TrafficReader;
use Tollbooth\Dashboard\Traffic\Window;
use Tollbooth\Inbound\Channel;
use Tollbooth\Inbound\Polling;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionHandling;
use Tollbooth\Inbound\ReceptionQuery;
use Tollbooth\Inbound\Receptions;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\ReceptionStoreInterface;
use Tollbooth\Monitoring\CallBreakdownInterface;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallRecord;
use Twig\Environment;

/**
 * @internal
 */
final readonly class InboundController
{
    public function __construct(
        private InboundBoard $board,
        private ReceptionStoreInterface $store,
        private Receptions $receptions,
        private ReceptionHandling $handling,
        private Polling $polling,
        private StartedObjects $started,
        private DashboardAccess $access,
        private FormGuard $guard,
        private Shell $shell,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private ?TokenStorageInterface $tokens = null,
        private ?TrafficReader $traffic = null,
        private ?CallBreakdownInterface $breakdown = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function sources(): Response
    {
        $rows = $this->board->rows();

        return $this->render('inbound.html.twig', [
            'rows' => $rows,
            'totals' => [
                'received' => array_sum(array_column($rows, 'received')),
                'replay' => array_sum(array_map(static fn (array $row): int => ($row['counts']['failed'] ?? 0) + ($row['counts']['quarantined'] ?? 0), $rows)),
                'rejected' => array_sum(array_map(static fn (array $row): int => $row['counts']['rejected'] ?? 0, $rows)),
                'problems' => \count(array_filter($rows, static fn (array $row): bool => 'ok' !== $row['health']->status->value)),
            ],
        ]);
    }

    public function source(Request $request, string $source): Response
    {
        $row = $this->board->source($source) ?? throw new NotFoundHttpException(\sprintf('No inbound source "%s".', $source));
        $receptions = $this->store->find(new ReceptionQuery($source, limit: 30));
        if (Channel::Webhook !== $row['source']->channel) {
            return $this->render('inbound_source.html.twig', [
                'row' => $row,
                'receptions' => $receptions,
                'polled' => $request->query->get('polled'),
            ]);
        }

        // A webhook is drawn as an endpoint is: its calls come from the monitoring, its pipeline from its checks.
        $range = Range::fromQuery($request->query->get('range'));
        $traffic = $this->traffic($source, $range);

        return $this->render('inbound_webhook.html.twig', [
            'row' => $row,
            'receptions' => $receptions,
            'range' => $range,
            'ranges' => Range::cases(),
            'monitored' => null !== $this->traffic,
            'traffic' => $traffic,
            'steps' => WebhookPipeline::steps($row['source'], $traffic->statuses ?? [], $row['counts']),
            'calls' => null === $this->traffic ? [] : $this->traffic->recent($this->window($range), CallRecord::WEBHOOKS, $source, 20),
        ]);
    }

    private function traffic(string $source, Range $range): ?TrafficPanel
    {
        if (null === $this->traffic) {
            return null;
        }
        $window = $this->window($range);
        $filter = new CallQuery(endpoint: $source, group: CallRecord::WEBHOOKS);

        return new TrafficPanel(
            $this->traffic->total($window, CallRecord::WEBHOOKS, $source),
            $this->breakdown?->statuses($window->from, $window->to, $filter) ?? [],
            $this->traffic->buckets($window, $range->buckets(), CallRecord::WEBHOOKS, $source),
            errors: $this->breakdown?->errors($window->from, $window->to, $filter, 6) ?? [],
        );
    }

    private function window(Range $range): Window
    {
        return Window::ending(($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp(), $range);
    }

    public function receptions(Request $request): Response
    {
        $source = $request->query->getString('source');
        $source = $this->board->has($source) ? $source : null;
        $state = ReceptionState::tryFrom($request->query->getString('state'));
        $states = match (true) {
            null !== $state => [$state],
            'replay' === $request->query->getString('state') => [ReceptionState::Failed, ReceptionState::Quarantined],
            default => [],
        };

        return $this->render('inbound_receptions.html.twig', [
            'receptions' => $this->store->find(new ReceptionQuery($source, $states, limit: 100)),
            'source' => $source,
            'state' => $request->query->getString('state'),
            'sources' => $this->board->names(),
            'states' => ['replay', ...array_map(static fn (ReceptionState $state): string => $state->value, ReceptionState::cases())],
        ]);
    }

    public function reception(Request $request, string $id): Response
    {
        $reception = $this->find($id);
        $preview = null;
        if ($this->access->can('operate') && null !== $reception->contentPath) {
            try {
                $preview = ContentPreview::of($reception, $this->receptions->content($reception));
            } catch (\Throwable) {
                $preview = ['kind' => 'missing', 'text' => '', 'rows' => [], 'truncated' => false];
            }
        }

        return $this->render('inbound_reception.html.twig', [
            'reception' => $reception,
            'attempts' => $this->store->attempts($reception->id),
            'started' => $this->started->by('reception', $reception->id),
            'preview' => $preview,
            'can_replay' => $reception->state->canReplay() && null !== $reception->contentPath,
            'replayed' => $request->query->get('replayed'),
            'headers' => array_filter($reception->metadata, static fn (string $key): bool => str_starts_with($key, 'header.'), \ARRAY_FILTER_USE_KEY),
            'details' => array_filter($reception->metadata, static fn (string $key): bool => !str_starts_with($key, 'header.'), \ARRAY_FILTER_USE_KEY),
        ]);
    }

    public function content(string $id): Response
    {
        $reception = $this->find($id);
        if (null === $reception->contentPath) {
            throw new NotFoundHttpException('This reception kept no content.');
        }
        $content = $this->receptions->content($reception);
        $name = $reception->metadata['name'] ?? $reception->id.self::extension($reception);

        return new StreamedResponse(static function () use ($content): void {
            $stream = $content->stream();
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => \sprintf('attachment; filename="%s"', addcslashes(basename($name), '"\\')),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function replay(Request $request, string $id): RedirectResponse
    {
        $reception = $this->find($id);
        $this->guard->check($request, 'inbound_replay', $reception->id);
        $result = $this->handling->handle($reception->id, replay: true, operator: $this->operator());

        return new RedirectResponse($this->urls->generate(Routes::INBOUND_RECEPTION, ['id' => $reception->id, 'replayed' => $result?->state->value]), 303);
    }

    public function poll(Request $request, string $source): RedirectResponse
    {
        $row = $this->board->source($source) ?? throw new NotFoundHttpException(\sprintf('No inbound source "%s".', $source));
        if (Channel::Webhook === $row['source']->channel) {
            throw new NotFoundHttpException('A webhook source is not polled.');
        }
        $this->guard->check($request, 'inbound_poll', $source);
        $result = $this->polling->poll($source);

        return new RedirectResponse($this->urls->generate(Routes::INBOUND_SOURCE, ['source' => $source, 'polled' => null === $result->error ? ($result->skipped ? 'skipped' : (string) $result->received) : 'failed']), 303);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function render(string $template, array $parameters): Response
    {
        return new Response($this->twig->render('@TollboothDashboard/'.$template, [...$this->shell->context(null, 'inbound'), ...$parameters]), headers: ['Cache-Control' => 'no-store']);
    }

    private function find(string $id): Reception
    {
        return (1 === preg_match('/^[0-9a-f]{26}$/', $id) ? $this->store->get($id) : null) ?? throw new NotFoundHttpException(\sprintf('No reception "%s".', $id));
    }

    private function operator(): ?string
    {
        return $this->tokens?->getToken()?->getUserIdentifier();
    }

    private static function extension(Reception $reception): string
    {
        return match (true) {
            str_contains((string) $reception->contentType, 'json') => '.json',
            str_contains((string) $reception->contentType, 'csv') => '.csv',
            'message/rfc822' === $reception->contentType => '.eml',
            default => '.bin',
        };
    }
}
