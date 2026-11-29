<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Psr\Clock\ClockInterface;
use Switchyard\Kit\Navigation\Tone;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tollbooth\Core\Health\CheckResult;
use Tollbooth\Core\Health\HealthStatus;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\Consumers\ConsumerRow;
use Tollbooth\Dashboard\DashboardRouteProvider as Routes;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Inbound\InboundBoard;
use Tollbooth\Dashboard\Shell;
use Tollbooth\Dashboard\Suite\TollboothSummaryProvider;
use Tollbooth\Dashboard\Traffic\Range;
use Tollbooth\Dashboard\Traffic\TrafficReader;
use Tollbooth\Dashboard\Traffic\Window;
use Tollbooth\Inbound\PollState;
use Tollbooth\Inbound\ReceptionState;
use Tollbooth\Inbound\Source;
use Twig\Environment;

/**
 * Tollbooth's home page, its entry point: what needs someone, the figures of the last 24 hours, the APIs,
 * the busiest consumers and the inbound sources. It only links to them: no action is taken from here.
 *
 * @internal
 *
 * @phpstan-type BoardRow array{source: Source, health: CheckResult, findings: list<array{status: HealthStatus, key: string, parameters: array<string, int|string>, text: string}>, expectation: string, last: ?\DateTimeImmutable, counts: array<string, int>, received: int, poll: ?PollState}
 */
final readonly class HomeController
{
    private const int TOP_CONSUMERS = 3;

    public function __construct(
        private GroupCatalog $groups,
        private Shell $shell,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private ?ConsumerDirectory $directory = null,
        private ?TrafficReader $traffic = null,
        private ?InboundBoard $inbound = null,
        private ?TollboothSummaryProvider $summary = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function __invoke(): Response
    {
        $window = Window::ending(($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp(), Range::Day);
        $rows = $this->inbound?->rows() ?? [];

        $apis = [];
        foreach ($this->groups->names() as $name) {
            $apis[] = [
                'name' => $name,
                'mount' => $this->groups->mount($name),
                'endpoints' => \count($this->groups->endpoints($name)),
                'stats' => $this->traffic?->total($window, $name),
            ];
        }
        $calls = null === $this->traffic ? null : TrafficReader::sum(array_values(array_filter(array_column($apis, 'stats'))));

        $consumers = [];
        if (null !== $this->traffic && null !== $this->directory) {
            $consumers = array_values(array_filter($this->directory->rows(), static fn (ConsumerRow $row): bool => $row->calls() > 0 && !$row->anonymous()));
            $consumers = \array_slice($consumers, 0, self::TOP_CONSUMERS);
        }

        return new Response($this->twig->render('@TollboothDashboard/home.html.twig', [
            ...$this->shell->context(null, 'home'),
            'apis' => $apis,
            'endpoints' => array_sum(array_column($apis, 'endpoints')),
            'keys' => $this->directory?->keyCount(),
            'calls' => $calls,
            'consumers' => $consumers,
            'inbound' => null !== $this->inbound,
            'rows' => $rows,
            'received' => array_sum(array_column($rows, 'received')),
            'refused' => array_sum(array_map(static fn (array $row): int => $row['counts'][ReceptionState::Rejected->value] ?? 0, $rows)),
            'attention' => $this->attention($rows),
        ]), headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * The inbound sources in trouble, then the API lines of the suite summary, worst first.
     *
     * @param list<BoardRow> $rows
     *
     * @return list<array{tone: string, subject: ?string, text: string, url: ?string}>
     */
    private function attention(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $status = $row['health']->status->value;
            if ('ok' === $status) {
                continue;
            }
            foreach ($row['findings'] as $finding) {
                if ('ok' === $finding['status']->value) {
                    continue;
                }
                $lines[] = [
                    'tone' => 'critical' === $finding['status']->value ? 'bad' : 'warning',
                    'subject' => $row['source']->name,
                    'text' => $this->translator->trans('dashboard.inbound.finding.'.$finding['key'], $finding['parameters'], 'tollbooth'),
                    'url' => $this->urls->generate(Routes::INBOUND_SOURCE, ['source' => $row['source']->name]),
                ];
            }
        }
        foreach ($this->summary?->attention() ?? [] as $line) {
            $lines[] = ['tone' => Tone::Bad === $line->tone ? 'bad' : 'warning', 'subject' => null, 'text' => $line->text, 'url' => $line->url];
        }
        usort($lines, static fn (array $a, array $b): int => ('bad' === $b['tone']) <=> ('bad' === $a['tone']));

        return $lines;
    }
}
