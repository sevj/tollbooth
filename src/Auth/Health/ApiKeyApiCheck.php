<?php

declare(strict_types=1);

namespace Tollbooth\Auth\Health;

use Tollbooth\Auth\ApiKey\ApiKeyProviderInterface;
use Tollbooth\Auth\ApiKey\ListableApiKeyProviderInterface;
use Tollbooth\Core\Health\CheckResult;
use Tollbooth\Core\Health\HealthCheckInterface;

/**
 * Every key opens one API: a key without one (stored before keys had one), or with one no group declares any
 * more, is refused on every call. That is critical: its consumer is cut off.
 *
 * @internal
 */
final readonly class ApiKeyApiCheck implements HealthCheckInterface
{
    /**
     * @param list<string> $apis the APIs a key may give access to
     */
    public function __construct(
        private ApiKeyProviderInterface $keys,
        private array $apis,
    ) {
    }

    public function name(): string
    {
        return 'api_key_api';
    }

    public function check(): CheckResult
    {
        if (!$this->keys instanceof ListableApiKeyProviderInterface) {
            return CheckResult::ok('The key provider cannot list its keys.', 'api_key_api.unlisted');
        }

        $none = [];
        $gone = [];
        $count = 0;
        foreach ($this->keys->all() as $key) {
            ++$count;
            if (null === $key->api) {
                $none[] = $key->name;
            } elseif (!\in_array($key->api, $this->apis, true)) {
                $gone[] = $key->name;
            }
        }

        if ([] !== $none) {
            return CheckResult::critical(\sprintf('%s give%s access to no API, so every call with %s is refused: give each one an API on its consumer page.', implode(', ', $none), 1 === \count($none) ? 's' : '', 1 === \count($none) ? 'it' : 'them'), 'api_key_api.none', ['%count%' => \count($none), '%keys%' => implode(', ', $none)]);
        }
        if ([] !== $gone) {
            return CheckResult::critical(\sprintf('%s open%s an API that no longer exists, so every call with %s is refused.', implode(', ', $gone), 1 === \count($gone) ? 's' : '', 1 === \count($gone) ? 'it' : 'them'), 'api_key_api.gone', ['%count%' => \count($gone), '%keys%' => implode(', ', $gone)]);
        }

        return CheckResult::ok(match ($count) {
            0 => 'No key.',
            1 => 'The key opens one API.',
            default => \sprintf('Each of the %d keys opens one API.', $count),
        }, 'api_key_api.ok', ['%count%' => $count]);
    }
}
