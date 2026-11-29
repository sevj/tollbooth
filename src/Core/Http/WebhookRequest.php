<?php

declare(strict_types=1);

namespace Tollbooth\Core\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * What a webhook request tells the monitoring, as EndpointRequest does for API calls: its source, the
 * partner, how it is verified and why it was refused.
 *
 * @internal
 */
final class WebhookRequest
{
    private const string ATTRIBUTE = '_tollbooth_webhook';

    public static function mark(Request $request, string $source, string $partner, string $verification): void
    {
        $request->attributes->set(self::ATTRIBUTE, ['source' => $source, 'partner' => $partner, 'verification' => $verification, 'refusal' => null]);
    }

    public static function refuse(Request $request, string $reason): void
    {
        $webhook = self::of($request);
        if (null !== $webhook) {
            $request->attributes->set(self::ATTRIBUTE, ['refusal' => $reason] + $webhook);
        }
    }

    /**
     * @return array{source: string, partner: string, verification: string, refusal: ?string}|null
     */
    public static function of(Request $request): ?array
    {
        $webhook = $request->attributes->get(self::ATTRIBUTE);
        if (!\is_array($webhook) || !\is_string($webhook['source'] ?? null) || !\is_string($webhook['partner'] ?? null) || !\is_string($webhook['verification'] ?? null)) {
            return null;
        }

        return [
            'source' => $webhook['source'],
            'partner' => $webhook['partner'],
            'verification' => $webhook['verification'],
            'refusal' => \is_string($webhook['refusal'] ?? null) ? $webhook['refusal'] : null,
        ];
    }
}
