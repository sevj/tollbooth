<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Tollbooth\Dashboard\Endpoint\PipelineStep;
use Tollbooth\Inbound\Source;

/**
 * The steps a call to a webhook goes through, drawn as an endpoint's pipeline: the checks that answer it,
 * then the handling that runs after the answer. Each step says the status it answers with and, with
 * monitoring, the share of the calls that ended there.
 *
 * @internal
 */
final class WebhookPipeline
{
    /**
     * @param array<int, int>    $statuses calls per status over the range
     * @param array<string, int> $handled  receptions per state over the last 24 hours
     *
     * @return list<PipelineStep>
     */
    public static function steps(Source $source, array $statuses, array $handled): array
    {
        $total = array_sum($statuses);
        $share = static fn (int $status): ?float => 0 === $total ? null : ($statuses[$status] ?? 0) / $total;
        $verify = $source->verify;
        $ips = $verify['allowed_ips'];
        $short = null === $source->handler ? null : substr($source->handler, (int) strrpos('\\'.$source->handler, '\\'));

        return [
            new PipelineStep('size', [self::t('size', ['%size%' => self::bytes($source->maxBodySize)])], [413], $share(413)),
            new PipelineStep('ip', [] === $ips ? [self::t('any_address')] : [implode(', ', \array_slice($ips, 0, 2)).(\count($ips) > 2 ? ' +'.(\count($ips) - 2) : '')], [403], $share(403), off: [] === $ips),
            new PipelineStep('signature', match ($verify['type']) {
                'hmac' => [$verify['algorithm'].' · '.$verify['scheme'], (string) $verify['header']],
                'provider' => [self::t('provider'), (string) $verify['service']],
                default => [self::t('unsigned')],
            }, [401], $share(401), off: 'none' === $verify['type']),
            new PipelineStep('dedup', null === $source->eventId ? [self::t('no_event_id')] : [self::t('event_id', ['%path%' => $source->eventId])], [200], $share(200), true, null === $source->eventId),
            new PipelineStep('store', [self::t('kept', ['%days%' => round($source->contentRetention / 86400, 1)])], [202], $share(202), true),
            new PipelineStep('handle', [
                $source->pull ? self::t('pull') : (null !== $source->workflow ? self::t('workflow', ['%workflow%' => $source->workflow]) : ($short ?? '—')),
                self::t('handled', ['%handled%' => $handled['handled'] ?? 0, '%failed%' => ($handled['failed'] ?? 0) + ($handled['quarantined'] ?? 0)]),
            ], []),
        ];
    }

    private static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 && 0 === $bytes % 1048576 => ($bytes / 1048576).' MiB',
            $bytes >= 1024 && 0 === $bytes % 1024 => ($bytes / 1024).' KiB',
            default => $bytes.' B',
        };
    }

    /**
     * @param array<string, string|int|float> $parameters
     *
     * @return array{key: string, parameters: array<string, string|int>}
     */
    private static function t(string $key, array $parameters = []): array
    {
        return ['key' => $key, 'parameters' => array_map(static fn (string|int|float $value): string|int => \is_float($value) ? (string) $value : $value, $parameters)];
    }
}
