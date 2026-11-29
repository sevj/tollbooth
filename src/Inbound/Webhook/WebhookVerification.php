<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Webhook;

use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Tollbooth\Inbound\Source;

/**
 * @internal
 */
final readonly class WebhookVerification
{
    public function __construct(
        private ContainerInterface $verifiers,
    ) {
    }

    /**
     * @return string|null why the request is refused, or null when it is genuine
     */
    public function refusal(Source $source, Request $request, int $now): ?string
    {
        $verify = $source->verify;
        if ([] !== $verify['allowed_ips'] && !IpUtils::checkIp((string) $request->getClientIp(), $verify['allowed_ips'])) {
            return 'address not allowed';
        }

        return match ($verify['type']) {
            'none' => null,
            'hmac' => new HmacSignature(
                (string) $verify['secret'],
                $verify['algorithm'],
                $verify['encoding'],
                $verify['prefix'],
                $verify['scheme'],
                $verify['tolerance'],
            )->check($request->getContent(), $request->headers->get((string) $verify['header']), $now),
            'provider' => $this->provider($source)->verify($request, $source->name),
            default => \sprintf('unknown verification "%s"', $verify['type']),
        };
    }

    private function provider(Source $source): InboundVerifierInterface
    {
        $verifier = $this->verifiers->get((string) $source->verify['service']);
        if (!$verifier instanceof InboundVerifierInterface) {
            throw new \LogicException(\sprintf('The verifier of source "%s" must implement %s.', $source->name, InboundVerifierInterface::class));
        }

        return $verifier;
    }
}
