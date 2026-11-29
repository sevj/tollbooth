<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Inbound;

use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;

/**
 * The first 64 KiB of a reception, shaped for reading: JSON indented, CSV as a table, text as is.
 *
 * @internal
 */
final class ContentPreview
{
    private const int LIMIT = 65536;
    private const int ROWS = 25;

    /**
     * @return array{kind: string, text: string, rows: list<list<string>>, truncated: bool}
     */
    public static function of(Reception $reception, ReceptionContent $content): array
    {
        $stream = $content->stream();
        try {
            $head = (string) stream_get_contents($stream, self::LIMIT + 1);
        } finally {
            fclose($stream);
        }
        $truncated = \strlen($head) > self::LIMIT;
        $head = substr($head, 0, self::LIMIT);

        if (!mb_check_encoding($head, 'UTF-8') && !$truncated || str_contains($head, "\0")) {
            return ['kind' => 'binary', 'text' => '', 'rows' => [], 'truncated' => $truncated];
        }

        $type = strtolower((string) $reception->contentType);
        $name = strtolower($reception->metadata['name'] ?? '');
        $first = ltrim($head)[0] ?? '';
        if (!$truncated && (str_contains($type, 'json') || str_ends_with($name, '.json') || '{' === $first || '[' === $first)) {
            try {
                $decoded = json_decode($head, true, 512, \JSON_THROW_ON_ERROR);

                return ['kind' => 'json', 'text' => (string) json_encode($decoded, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 'rows' => [], 'truncated' => false];
            } catch (\JsonException) {
            }
        }

        if (str_contains($type, 'csv') || str_ends_with($name, '.csv')) {
            $lines = preg_split('/\r?\n/', rtrim($head, "\r\n")) ?: [];
            $delimiter = substr_count($lines[0] ?? '', ';') > substr_count($lines[0] ?? '', ',') ? ';' : ',';
            $rows = [];
            foreach (\array_slice($lines, 0, self::ROWS + 1) as $line) {
                $rows[] = array_map(strval(...), str_getcsv($line, $delimiter, '"', ''));
            }
            // Ragged lines (a reason only on refused ones) keep their columns: every row gets the widest's.
            $width = max(array_map(\count(...), $rows) ?: [0]);
            $rows = array_map(static fn (array $row): array => array_pad($row, $width, ''), $rows);

            return ['kind' => 'csv', 'text' => '', 'rows' => $rows, 'truncated' => $truncated || \count($lines) > self::ROWS + 1];
        }

        return ['kind' => 'text', 'text' => $head, 'rows' => [], 'truncated' => $truncated];
    }
}
