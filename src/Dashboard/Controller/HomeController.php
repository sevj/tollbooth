<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Dashboard\GroupCatalog;

/**
 * @internal
 */
final readonly class HomeController
{
    public function __construct(
        private GroupCatalog $groups,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * The APIs when the application declares endpoints, otherwise the inbound sources, otherwise the consumers.
     */
    public function __invoke(): RedirectResponse
    {
        if ([] !== $this->groups->names()) {
            return new RedirectResponse($this->urls->generate(DashboardRouteProvider::APIS));
        }

        try {
            return new RedirectResponse($this->urls->generate(DashboardRouteProvider::INBOUND));
        } catch (RouteNotFoundException) {
            return new RedirectResponse($this->urls->generate(DashboardRouteProvider::CONSUMERS));
        }
    }
}
