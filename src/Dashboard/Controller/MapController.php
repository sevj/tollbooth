<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Dashboard\Consumers\ConsumerDirectory;
use Tollbooth\Dashboard\Consumers\ConsumerRow;
use Tollbooth\Dashboard\Map\ApiMap;
use Tollbooth\Dashboard\Map\MapBuilder;
use Tollbooth\Dashboard\Map\MermaidExporter;
use Tollbooth\Dashboard\Shell;
use Tollbooth\Dashboard\Traffic\Range;
use Twig\Environment;

/**
 * @internal
 */
final readonly class MapController
{
    public function __construct(
        private MapBuilder $maps,
        private Shell $shell,
        private Environment $twig,
        private ?ApiKeyProviderInterface $keys = null,
        private ?ConsumerDirectory $directory = null,
    ) {
    }

    /**
     * The keys that open this API, busiest first when the calls are recorded.
     *
     * @return list<array{id: string, name: string, plan: ?string, calls: ?int}>
     */
    private function consumers(string $group): array
    {
        if (null !== $this->directory) {
            $rows = array_filter($this->directory->rows($group), static fn (ConsumerRow $row): bool => null !== $row->key);

            return array_values(array_map(static fn (ConsumerRow $row): array => ['id' => $row->id, 'name' => $row->name, 'plan' => $row->plan, 'calls' => $row->calls()], $rows));
        }
        if (!$this->keys instanceof ListableApiKeyProviderInterface) {
            return [];
        }

        $consumers = [];
        foreach ($this->keys->all() as $key) {
            if ($key->api === $group) {
                $consumers[] = ['id' => $key->id, 'name' => $key->name, 'plan' => $key->plan, 'calls' => null];
            }
        }

        return $consumers;
    }

    public function page(Request $request, string $group): Response
    {
        $range = Range::fromQuery($request->query->get('range'));
        $live = $this->maps->hasTraffic() && 'structure' !== $request->query->get('mode');
        $map = $this->map($group, $range, $live);

        return new Response($this->twig->render('@TollboothDashboard/map.html.twig', [
            ...$this->shell->context($group, 'map'),
            'map' => $map,
            'range' => $range,
            'ranges' => Range::cases(),
            'live' => $live,
            'traffic' => $this->maps->hasTraffic(),
            'consumers' => $this->consumers($group),
        ]), headers: ['Cache-Control' => 'no-store']);
    }

    public function mermaid(string $group): Response
    {
        return new Response(MermaidExporter::export($this->map($group, Range::Day, false)), headers: [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => \sprintf('attachment; filename="%s-map.mmd"', $group),
        ]);
    }

    private function map(string $group, Range $range, bool $live): ApiMap
    {
        return $this->maps->build($group, $range, $live) ?? throw new NotFoundHttpException(\sprintf('No endpoint belongs to the group "%s".', $group));
    }
}
