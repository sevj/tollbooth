<?php

declare(strict_types=1);

namespace Tollbooth\Dashboard\Endpoint;

/**
 * A description written in CommonMark, drawn as HTML for the dashboard: paragraphs with their soft line breaks
 * joined, bullet lists, `code` spans and **strong** text. Everything else is shown as written, escaped: the
 * documentation page renders the full syntax.
 *
 * @internal
 */
final class Prose
{
    public static function html(?string $text): string
    {
        if (null === $text || '' === trim($text)) {
            return '';
        }

        $html = [];
        foreach (preg_split('/\n[ \t]*\n/', trim(str_replace("\r", '', $text))) ?: [] as $block) {
            $items = preg_split('/^[ \t]*[-*+][ \t]+/m', $block) ?: [];
            if (\count($items) > 1 && '' === trim($items[0])) {
                $html[] = '<ul>'.implode('', array_map(static fn (string $item): string => '<li>'.self::inline($item).'</li>', \array_slice($items, 1))).'</ul>';
                continue;
            }
            $html[] = '<p>'.self::inline($block).'</p>';
        }

        return implode('', $html);
    }

    private static function inline(string $text): string
    {
        $text = htmlspecialchars(trim((string) preg_replace('/\s*\n\s*/', ' ', $text)), \ENT_QUOTES | \ENT_SUBSTITUTE);
        $text = (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);

        return (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text);
    }
}
