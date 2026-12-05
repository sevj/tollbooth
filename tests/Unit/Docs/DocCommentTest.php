<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;
use Tollbooth\Docs\DocComment;

final class DocCommentTest extends TestCase
{
    public function testSplitsTheSummaryFromTheDescriptionAndKeepsMarkdown(): void
    {
        $comment = DocComment::parse(<<<'PHP'
            /**
             * Median prices of the sales,
             * by territory and year.
             *
             * Under 5 sales, the prices are null.
             *
             * - no Moselle
             *   nor Alsace
             *
             * @param array<string, int> $filters   the filters, by column,
             *                                      a null value ignored
             * @param ...$codes territory codes
             * @return list<Price>
             */
            PHP);

        self::assertSame('Median prices of the sales, by territory and year.', $comment->summary);
        self::assertSame("Under 5 sales, the prices are null.\n\n- no Moselle\n  nor Alsace", $comment->description);
        self::assertSame('The filters, by column, a null value ignored', $comment->param('filters'));
        self::assertSame('Territory codes', $comment->param('codes'));
        self::assertNull($comment->param('missing'));
    }

    public function testATagOnlyDocblockHasNoProse(): void
    {
        $comment = DocComment::parse('/** @var list<string> */');

        self::assertNull($comment->summary);
        self::assertNull($comment->text());
        self::assertNull(DocComment::parse(false)->summary);
    }

    public function testAOneLineDocblockIsItsSummary(): void
    {
        self::assertSame('The code of the commune.', DocComment::parse('/** The code of the commune. */')->text());
    }
}
