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
    private const string MARK = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="3" height="16" style="fill: var(--sy-text)"></rect><rect x="5" y="6" width="18" height="5" style="fill: var(--sy-accent)"></rect><path d="M8 6h3l-2.5 5h-3zM15 6h3l-2.5 5h-3z" style="fill: var(--sy-side)"></path></svg>';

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
