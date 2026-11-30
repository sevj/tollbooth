<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Tollbooth's health page moved to its block of the suite's general page: its checks, findings, facts and
 * probes are there. The old address leads to it.
 *
 * @internal
 */
final readonly class HealthController
{
    public const string FRAGMENT = 'tollbooth';

    public function __construct(
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse(self::suite($this->urls), 301);
    }

    /**
     * Tollbooth's block of the suite's general page; "/switchyard#tollbooth" when the suite's routes are not
     * loaded.
     */
    public static function suite(UrlGeneratorInterface $urls): string
    {
        try {
            return $urls->generate('switchyard_home', ['_fragment' => self::FRAGMENT]);
        } catch (\Throwable) {
            return '/switchyard#'.self::FRAGMENT;
        }
    }
}
