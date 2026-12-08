<?php

declare(strict_types=1);

namespace Tollbooth\Mcp;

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
use Tollbooth\Monitoring\CallQuery;
use Tollbooth\Monitoring\CallReaderInterface;
use Tollbooth\Monitoring\CallRecord;

/**
 * The API calls the requests screen lists, newest first: never a header, a body, a query string or an address.
 *
 * @internal
 */
final readonly class ListRequestsTool implements AgentToolInterface
{
    public function __construct(
        private CallReaderInterface $calls,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function definition(): AgentTool
    {
        return new AgentTool(
            'tollbooth_list_requests',
            'Tollbooth API calls',
            'The calls to the application\'s APIs, newest first: endpoint, method, status, duration, consumer, the error of a failed one, and its reference (tollbooth:call:<id>) for switchyard_get_object, which gives what the call started in the other products. Filter by API, endpoint, consumer, status or status class, minimum duration. It never returns headers, bodies, query strings or IP addresses.',
            new InputSchema()
                ->string('api', 'Only this API, by its name as tollbooth_list_endpoints gives it ("shop").')
                ->string('endpoint', 'Only this endpoint, by its name as tollbooth_list_endpoints gives it.')
                ->string('consumer', 'Only this consumer\'s calls, by its id.')
                ->integer('status', 'Only the calls that ended with this status (404, 422…).', 100, 599)
                ->enum('status_class', ['2xx', '3xx', '4xx', '5xx'], 'Only the calls of this status class.')
                ->integer('min_ms', 'Only the calls that took at least this many milliseconds.', 0)
                ->period()
                ->limit()
                ->cursor(),
            'tollbooth',
        );
    }

    public function call(AgentToolArguments $arguments, AgentToolContext $context): AgentToolResult
    {
        $period = $arguments->period();
        $cursor = $arguments->cursor();
        if (null !== $cursor && 1 !== preg_match('/^[0-9a-f]{26}$/', $cursor)) {
            throw new AgentToolFailure('This cursor was not given by tollbooth_list_requests.');
        }
        $class = $arguments->string('status_class');
        $limit = $arguments->limit();
        $found = $this->calls->recent(new CallQuery(
            endpoint: $arguments->string('endpoint'),
            group: $arguments->string('api'),
            consumerId: $arguments->string('consumer'),
            statusClass: null === $class ? null : (int) $class[0],
            since: $period->from->getTimestamp() * 1000,
            before: $cursor,
            limit: $limit + 1,
            status: $arguments->has('status') ? $arguments->integer('status') : null,
            minDuration: $arguments->has('min_ms') ? (float) $arguments->integer('min_ms') : null,
        ));
        $until = $period->to->getTimestamp() * 1000;
        $found = array_values(array_filter($found, static fn (CallRecord $call): bool => $call->occurredAt <= $until));
        $next = \count($found) > $limit ? $found[$limit - 1]->id : null;
        $found = \array_slice($found, 0, $limit);

        $rows = [];
        $data = [];
        foreach ($found as $call) {
            $url = $context->absolute($this->urls->generate(DashboardRouteProvider::REQUESTS, ['group' => $call->group, 'call' => $call->id]));
            $at = (new \DateTimeImmutable('@'.intdiv($call->occurredAt, 1000)))->format('Y-m-d H:i:s');
            $rows[] = [
                Markdown::link($at, $url),
                Markdown::cell($call->method.' '.$call->endpoint),
                (string) $call->status,
                (string) round($call->duration),
                Markdown::cell($call->consumerName),
                Markdown::reference('tollbooth:call:'.$call->id),
                Markdown::cell($call->error),
            ];
            $data[] = [
                'reference' => 'tollbooth:call:'.$call->id,
                'at' => (new \DateTimeImmutable('@'.intdiv($call->occurredAt, 1000)))->format(\DATE_ATOM),
                'api' => $call->group,
                'endpoint' => $call->endpoint,
                'method' => $call->method,
                'status' => $call->status,
                'ms' => round($call->duration, 1),
                'consumer' => ['id' => $call->consumerId, 'name' => $call->consumerName, 'auth' => $call->authMethod],
                'error' => $call->error,
                'url' => $url,
            ];
        }

        $text = [] === $rows
            ? \sprintf('No call matches in %s.', $period->describe())
            : \sprintf("%d calls, newest first.\n\n%s", \count($rows), Markdown::table(['At (UTC)', 'Endpoint', 'Status', 'ms', 'Consumer', 'Reference', 'Error'], $rows));
        if (null !== $next) {
            $text .= \sprintf("\n\nMore calls: next_cursor \"%s\".", $next);
        }

        return new AgentToolResult($text, ['calls' => $data, 'next_cursor' => $next]);
    }
}
