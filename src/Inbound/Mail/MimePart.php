<?php

declare(strict_types=1);

namespace Tollbooth\Inbound\Mail;

/**
 * @internal
 */
final class MimePart
{
    private const int MAX_DEPTH = 10;

    /**
     * @return array{0: array<string, string>, 1: string} headers by lower-case name, unfolded, and the body
     */
    public static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $end = strpos($raw, "\n\n");
        $head = false === $end ? $raw : substr($raw, 0, $end);
        $body = false === $end ? '' : substr($raw, $end + 2);

        $headers = [];
        $name = null;
        foreach (explode("\n", $head) as $line) {
            if (null !== $name && '' !== $line && (' ' === $line[0] || "\t" === $line[0])) {
                $headers[$name] .= ' '.trim($line);
                continue;
            }
            $colon = strpos($line, ':');
            if (false === $colon) {
                $name = null;
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            $headers[$name] = isset($headers[$name]) && 'received' !== $name ? $headers[$name] : $value;
        }

        return [$headers, $body];
    }

    /**
     * @param array<string, string> $headers
     * @param list<MailAttachment>  $attachments
     * @param list<string>          $text
     */
    public static function walk(array $headers, string $body, array &$attachments, array &$text, int $depth = 0): void
    {
        [$type, $parameters] = self::parameters($headers['content-type'] ?? 'text/plain');
        if (str_starts_with($type, 'multipart/') && isset($parameters['boundary']) && $depth < self::MAX_DEPTH) {
            foreach (self::parts($body, $parameters['boundary']) as $part) {
                [$partHeaders, $partBody] = self::split($part);
                self::walk($partHeaders, $partBody, $attachments, $text, $depth + 1);
            }

            return;
        }

        $content = self::decodeBody($body, strtolower($headers['content-transfer-encoding'] ?? '7bit'));
        [$disposition, $dispositionParameters] = self::parameters($headers['content-disposition'] ?? '');
        $filename = $dispositionParameters['filename'] ?? $parameters['name'] ?? null;
        if (null !== $filename || 'attachment' === $disposition) {
            $attachments[] = new MailAttachment(self::decodeHeader($filename ?? 'attachment'), $type, $content);

            return;
        }
        if ('text/plain' === $type) {
            $charset = strtoupper($parameters['charset'] ?? 'UTF-8');
            $text[] = 'UTF-8' === $charset ? $content : (string) mb_convert_encoding($content, 'UTF-8', $charset);
        }
    }

    public static function decodeHeader(string $value): string
    {
        if (!str_contains($value, '=?')) {
            return $value;
        }
        $decoded = iconv_mime_decode($value, \ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return false === $decoded ? $value : $decoded;
    }

    /**
     * @return array{0: string, 1: array<string, string>} the lower-case value and its parameters
     */
    private static function parameters(string $header): array
    {
        $pieces = self::splitParameters($header);
        $value = strtolower(trim((string) array_shift($pieces)));
        $parameters = [];
        $continued = [];
        foreach ($pieces as $piece) {
            $equals = strpos($piece, '=');
            if (false === $equals) {
                continue;
            }
            $key = strtolower(trim(substr($piece, 0, $equals)));
            $raw = trim(substr($piece, $equals + 1));
            if (str_starts_with($raw, '"') && str_ends_with($raw, '"') && \strlen($raw) >= 2) {
                $raw = stripcslashes(substr($raw, 1, -1));
            }
            if (1 === preg_match('/^([^*]+)\*(\d+)?(\*)?$/', $key, $match)) {
                $raw = isset($match[3]) || (!isset($match[2]) && str_contains($raw, "''")) ? self::extendedValue($raw) : $raw;
                $continued[$match[1]][(int) ($match[2] ?? 0)] = $raw;
                continue;
            }
            $parameters[$key] = $raw;
        }
        foreach ($continued as $key => $parts) {
            ksort($parts);
            $parameters[$key] = implode('', $parts);
        }

        return [$value, $parameters];
    }

    /**
     * @return list<string>
     */
    private static function splitParameters(string $header): array
    {
        $pieces = [];
        $current = '';
        $quoted = false;
        $length = \strlen($header);
        for ($i = 0; $i < $length; ++$i) {
            $char = $header[$i];
            if ('"' === $char && (0 === $i || '\\' !== $header[$i - 1])) {
                $quoted = !$quoted;
            }
            if (';' === $char && !$quoted) {
                $pieces[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $pieces[] = $current;

        return $pieces;
    }

    private static function extendedValue(string $raw): string
    {
        $parts = explode("'", $raw, 3);
        if (3 !== \count($parts)) {
            return rawurldecode($raw);
        }
        $value = rawurldecode($parts[2]);
        $charset = strtoupper($parts[0]);

        return '' === $charset || 'UTF-8' === $charset ? $value : (string) mb_convert_encoding($value, 'UTF-8', $charset);
    }

    /**
     * @return list<string>
     */
    private static function parts(string $body, string $boundary): array
    {
        $parts = [];
        $chunks = explode("\n--".$boundary, "\n".$body);
        array_shift($chunks);
        foreach ($chunks as $chunk) {
            if (str_starts_with($chunk, '--')) {
                break;
            }
            $newline = strpos($chunk, "\n");
            $parts[] = false === $newline ? '' : substr($chunk, $newline + 1);
        }

        return $parts;
    }

    private static function decodeBody(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body) ?? '', false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }
}
