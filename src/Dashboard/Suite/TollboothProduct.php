<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Suite;

use Switchyard\Kit\Product\ProductInterface;
use Tollbooth\Dashboard\DashboardRouteProvider;

/**
 * @internal
 */
final readonly class TollboothProduct implements ProductInterface
{
    private const string MARK = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 11V6h9v14h-9v-3" style="fill: none; stroke: var(--sy-text); stroke-width: 2"></path><rect x="1" y="7.5" width="11" height="3" style="fill: var(--sy-accent)"></rect><path d="M4 7.5h2.5l-1.5 3h-2.5zM9 7.5h2.5l-1.5 3h-2.5z" style="fill: var(--sy-side)"></path><path d="M1.5 14h9.5" style="fill: none; stroke: var(--sy-accent); stroke-width: 2.4"></path><path d="M10.5 11.4l4.6 2.6-4.6 2.6z" style="fill: var(--sy-accent)"></path></svg>';

    public function __construct(private string $version)
    {
    }

    public function id(): string
    {
        return 'tollbooth';
    }

    public function name(): string
    {
        return 'Tollbooth';
    }

    public function version(): string
    {
        return $this->version;
    }

    public function homeRoute(): string
    {
        return DashboardRouteProvider::HOME;
    }

    public function mark(): string
    {
        return self::MARK;
    }

    public function tagline(): ?string
    {
        return null;
    }
}
