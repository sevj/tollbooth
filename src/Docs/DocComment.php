<?php

declare(strict_types=1);

namespace Tollbooth\Docs;

/**
 * The prose of a docblock, for the documentation: its first paragraph, the rest, and the text of its "@param" lines.
 *
 * @internal
 */
final readonly class DocComment
{
    /**
     * @param array<string, string> $params text by parameter name, without "$"
     */
    private function __construct(
        public ?string $summary,
        public ?string $description,
        private array $params,
    ) {
    }

    public static function parse(string|false|null $comment): self
    {
        if (!\is_string($comment) || '' === trim($comment)) {
            return new self(null, null, []);
        }

        $lines = [];
        foreach (preg_split('/\R/', $comment) ?: [] as $line) {
            // Keeps the indentation after "* " so that Markdown lists and code blocks survive.
            $line = (string) preg_replace('#^\s*/\*\*\s?|\s*\*/\s*$|^\s*\*(?: |$)#', '', rtrim($line));
            $lines[] = $line;
        }

        // The prose ends at the first tag; a "@param" text goes on over the lines that follow it, up to a blank one.
        $prose = [];
        $params = [];
        $tagged = false;
        $param = null;
        foreach ($lines as $line) {
            if (preg_match('/^\s*@(\w[\w-]*)\s*(.*)$/', $line, $tag)) {
                $tagged = true;
                // The type may hold spaces (array<string, int>): the name is the first "$word".
                $param = 'param' === $tag[1] && preg_match('/(?:^|\s)&?(?:\.\.\.)?\$(\w+)(?:\s+(.*))?$/', $tag[2], $match) ? $match[1] : null;
                if (null !== $param) {
                    $params[$param] = $match[2] ?? '';
                }
            } elseif (null !== $param && '' !== trim($line)) {
                $params[$param] .= ' '.trim($line);
            } elseif ($tagged) {
                $param = null;
            } else {
                $prose[] = $line;
            }
        }

        $text = trim(implode("\n", $prose));
        $paragraphs = '' === $text ? [] : preg_split('/\n\s*\n/', $text, 2);
        $summary = isset($paragraphs[0]) ? trim((string) preg_replace('/\s*\n\s*/', ' ', $paragraphs[0])) : null;
        $description = isset($paragraphs[1]) ? self::dedent($paragraphs[1]) : null;

        return new self(
            '' === $summary ? null : $summary,
            '' === $description ? null : $description,
            array_filter(array_map(static fn (string $text): string => trim($text), $params), static fn (string $text): bool => '' !== $text),
        );
    }

    /**
     * With a capital: coding standards often write "@param" texts in lower case, a documentation reads sentences.
     */
    public function param(string $name): ?string
    {
        return isset($this->params[$name]) ? ucfirst($this->params[$name]) : null;
    }

    /**
     * The summary and the description in one text, for a field: a property's docblock has no title.
     */
    public function text(): ?string
    {
        return null === $this->summary ? null : $this->summary.(null === $this->description ? '' : "\n\n".$this->description);
    }

    private static function dedent(string $text): string
    {
        $lines = explode("\n", rtrim($text));
        $indents = array_map(static fn (string $line): int => \strlen($line) - \strlen(ltrim($line)), array_filter($lines, static fn (string $line): bool => '' !== trim($line)));
        $indent = [] === $indents ? 0 : min($indents);

        return trim(implode("\n", array_map(static fn (string $line): string => substr($line, $indent), $lines)), "\n");
    }
}
