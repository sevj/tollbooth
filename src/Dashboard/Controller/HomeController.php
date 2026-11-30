<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\Response;
use Tollbooth\Dashboard\Home\HomeStatus;
use Tollbooth\Dashboard\Shell;
use Twig\Environment;

/**
 * Tollbooth's home page: one sentence on how Tollbooth is doing, and a way to what needs someone. The figures
 * live on the screens of the APIs and of the inbound sources; nothing is done from here.
 *
 * @internal
 */
final readonly class HomeController
{
    public function __construct(
        private HomeStatus $status,
        private Shell $shell,
        private Environment $twig,
    ) {
    }

    public function __invoke(): Response
    {
        return new Response($this->twig->render('@TollboothDashboard/home.html.twig', [
            ...$this->shell->context(null, 'home'),
            'status' => $this->status->current(),
        ]), headers: ['Cache-Control' => 'no-store']);
    }
}
