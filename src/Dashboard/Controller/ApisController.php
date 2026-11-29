<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Dashboard\Shell;
use Twig\Environment;

/**
 * The APIs the application exposes, one per endpoint group. With a single API, its map opens straight away.
 *
 * @internal
 */
final readonly class ApisController
{
    public function __construct(
        private GroupCatalog $groups,
        private Shell $shell,
        private Environment $twig,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(): Response
    {
        $names = $this->groups->names();
        if (1 === \count($names)) {
            return new RedirectResponse($this->urls->generate(DashboardRouteProvider::MAP, ['group' => $names[0]]));
        }

        $apis = [];
        foreach ($names as $name) {
            $apis[] = ['name' => $name, 'mount' => $this->groups->mount($name), ...$this->shell->menu($name)];
        }

        return new Response($this->twig->render('@TollboothDashboard/apis.html.twig', [
            ...$this->shell->context(null, 'apis'),
            'apis' => $apis,
        ]), headers: ['Cache-Control' => 'no-store']);
    }
}
