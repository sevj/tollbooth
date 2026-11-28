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
    public function __construct(private string $path)
    {
    }

    public function __invoke(Request $request, string $screen, string $group, string $rest = ''): RedirectResponse
    {
        $query = $request->getQueryString();
        $target = rtrim($this->path, '/').'/'.$group.'/'.('status' === $screen ? 'health' : $screen).$rest;

        return new RedirectResponse(null === $query ? $target : $target.'?'.$query, RedirectResponse::HTTP_MOVED_PERMANENTLY);
    }
}
