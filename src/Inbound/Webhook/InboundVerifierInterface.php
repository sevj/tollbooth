<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Webhook;

use Symfony\Component\HttpFoundation\Request;

/**
 * A host service checking that a webhook comes from its partner, for `verify: { type: provider }`.
 */
interface InboundVerifierInterface
{
    /**
     * @return string|null why the request is refused, or null when it is genuine
     */
    public function verify(Request $request, string $source): ?string;
}
