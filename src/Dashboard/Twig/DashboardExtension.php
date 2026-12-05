<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Twig;

use Symfony\Component\HttpFoundation\Response;
use Tollbooth\Dashboard\Access\DashboardAccess;
use Tollbooth\Dashboard\Endpoint\PhpHighlighter;
use Tollbooth\Dashboard\Endpoint\Prose;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @internal
 */
final class DashboardExtension extends AbstractExtension
{
    public function __construct(private readonly ?DashboardAccess $access = null)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('tb_can', fn (string $level): bool => $this->access?->can($level) ?? true),
            new TwigFunction('tb_php', PhpHighlighter::highlight(...), ['is_safe' => ['html']]),
            new TwigFunction('tb_prose', Prose::html(...), ['is_safe' => ['html']]),
            new TwigFunction('tb_status_text', static fn (int $status): string => Response::$statusTexts[$status] ?? ''),
        ];
    }
}
