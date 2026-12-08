<?php

declare(strict_types=1);

namespace Tollbooth\Mcp;

use Psr\Clock\ClockInterface;
use Switchyard\Kit\Mcp\AgentTool;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolFailure;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Kit\Mcp\AgentToolResult;
use Switchyard\Kit\Mcp\InputSchema;
use Switchyard\Kit\Mcp\Markdown;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Tollbooth\Dashboard\DashboardRouteProvider;
use Tollbooth\Dashboard\GroupCatalog;
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;

/**
 * Each API's endpoints with their traffic over a window, worst first: what the endpoints screens show.
 *
 * @internal
 */
final readonly class ListEndpointsTool implements AgentToolInterface
{
    public function __construct(
        private GroupCatalog $groups,
        private CallReaderInterface $calls,
        private UrlGeneratorInterface $urls,
        private ClockInterface $clock,
    ) {
    }

    public function definition(): AgentTool
    {
        return new AgentTool(
            'tollbooth_list_endpoints',
            'Tollbooth endpoints',
            'The endpoints of the application\'s APIs with their calls over a window: method and path template, calls, 4xx, 5xx, throttled (429), error rate, p50 and p95; the most server errors first, then the highest error rate. Endpoints with no call are listed last, so an agent sees what is never called. Filter by API or consumer. Then tollbooth_list_requests for an endpoint\'s calls.',
            new InputSchema()
                ->string('api', 'Only this API, by its name as the rows give it ("shop").')
                ->string('consumer', 'Only the calls of this consumer, by its id.')
                ->period(),
            'tollbooth',
        );
    }

    public function call(AgentToolArguments $arguments, AgentToolContext $context): AgentToolResult
    {
        $period = $arguments->period();
        $api = $arguments->string('api');
        $names = $this->groups->names();
        if (null !== $api && !\in_array($api, $names, true)) {
            throw new AgentToolFailure(\sprintf('No API "%s". The APIs: %s.', $api, implode(', ', $names) ?: 'none'));
        }
        $from = $period->from->getTimestamp();
        $to = min($period->to->getTimestamp(), $this->clock->now()->getTimestamp()) + 60;

        $entries = [];
        foreach (null === $api ? $names : [$api] as $group) {
            $stats = [];
            foreach ($this->calls->totals($from, $to, 'endpoint', new CallQuery(group: $group, consumerId: $arguments->string('consumer'))) as $one) {
                $stats[$one->key] = $one;
            }
            foreach ($this->groups->endpoints($group) as $endpoint) {
                $one = $stats[$endpoint->name] ?? null;
                $entries[] = [
                    'api' => $group,
                    'endpoint' => $endpoint->name,
                    'method' => $endpoint->method,
                    'path' => $this->groups->publicPath($endpoint),
                    'calls' => $one->calls ?? 0,
                    'client_errors' => $one->clientErrors ?? 0,
                    'server_errors' => $one->serverErrors ?? 0,
                    'throttled' => $one->throttled ?? 0,
                    'error_rate' => null === $one || 0 === $one->calls ? null : round($one->errorRate() * 100, 1),
                    'p50_ms' => self::ms($one?->percentile(0.5)),
                    'p95_ms' => self::ms($one?->percentile(0.95)),
                    'deprecated' => null !== $endpoint->deprecation,
                    'url' => $context->absolute($this->urls->generate(DashboardRouteProvider::ENDPOINT, ['group' => $group, 'name' => $endpoint->name])),
                ];
            }
        }
        usort($entries, static fn (array $a, array $b): int => [$b['calls'] > 0, $b['server_errors'], $b['error_rate'] ?? 0.0, $b['calls']] <=> [$a['calls'] > 0, $a['server_errors'], $a['error_rate'] ?? 0.0, $a['calls']]);

        $rows = array_map(static fn (array $entry): array => [
            Markdown::link($entry['method'].' '.$entry['path'], $entry['url']),
            Markdown::cell($entry['api']),
            (string) $entry['calls'],
            (string) $entry['client_errors'],
            (string) $entry['server_errors'],
            (string) $entry['throttled'],
            null === $entry['error_rate'] ? '' : $entry['error_rate'].' %',
            null === $entry['p95_ms'] ? '' : (string) $entry['p95_ms'],
        ], $entries);
        $idle = \count(array_filter($entries, static fn (array $entry): bool => 0 === $entry['calls']));
        $text = [] === $rows
            ? 'No endpoint declared.'
            : \sprintf("%d endpoints, %d not called in %s.\n\n%s", \count($entries), $idle, $period->describe(), Markdown::table(['Endpoint', 'API', 'Calls', '4xx', '5xx', '429', 'Errors', 'p95 ms'], $rows));

        return new AgentToolResult($text, ['endpoints' => $entries]);
    }

    private static function ms(?float $value): ?float
    {
        return null === $value ? null : round($value, 1);
    }
}
