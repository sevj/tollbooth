<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Webhook;

/**
 * @internal
 */
final readonly class HmacSignature
{
    public function __construct(
        private string $secret,
        private string $algorithm = 'sha256',
        private string $encoding = 'hex',
        private string $prefix = '',
        private string $scheme = 'plain',
        private int $tolerance = 300,
    ) {
    }

    /**
     * @return string|null why the signature is refused, or null when it matches
     */
    public function check(string $body, ?string $header, int $now): ?string
    {
        if (null === $header || '' === trim($header)) {
            return 'signature missing';
        }

        if ('timestamped' === $this->scheme) {
            $parts = [];
            foreach (explode(',', $header) as $part) {
                [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
                $parts[$key][] = $value;
            }
            $timestamp = $parts['t'][0] ?? '';
            if (!ctype_digit($timestamp)) {
                return 'timestamp missing';
            }
            if (abs($now - (int) $timestamp) > $this->tolerance) {
                return 'timestamp outside the tolerance';
            }
            $expected = $this->sign($timestamp.'.'.$body);
            foreach ($parts['v1'] ?? [] as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return null;
                }
            }

            return 'signature mismatch';
        }

        $candidate = trim($header);
        if ('' !== $this->prefix) {
            if (!str_starts_with($candidate, $this->prefix)) {
                return 'signature prefix missing';
            }
            $candidate = substr($candidate, \strlen($this->prefix));
        }

        return hash_equals($this->sign($body), $candidate) ? null : 'signature mismatch';
    }

    public function sign(string $payload): string
    {
        $raw = hash_hmac($this->algorithm, $payload, $this->secret, true);

        return 'base64' === $this->encoding ? base64_encode($raw) : bin2hex($raw);
    }
}
