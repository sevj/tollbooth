<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
final readonly class LegacyRedirectController
{
    private const array GLOBAL_SCREENS = ['consumers', 'health', 'configuration', 'inbound'];

    public function __construct(private string $path)
    {
    }

    public function __invoke(Request $request, string $screen, string $group, string $rest = ''): RedirectResponse
    {
        $query = $request->getQueryString();
        $screen = 'status' === $screen ? 'health' : $screen;
        // The screens of an API live under /apis/{group}; consumers, inbound, health and configuration belong to no API.
        $target = rtrim($this->path, '/').(\in_array($screen, self::GLOBAL_SCREENS, true) ? '' : '/apis/'.$group).'/'.$screen.$rest;

        return new RedirectResponse(null === $query ? $target : $target.'?'.$query, RedirectResponse::HTTP_MOVED_PERMANENTLY);
    }
}
