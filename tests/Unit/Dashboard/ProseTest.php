<?php

declare(strict_types=1);

namespace Tollbooth\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use Tollbooth\Dashboard\Endpoint\Prose;

final class ProseTest extends TestCase
{
    public function testJoinsSoftLineBreaksAndDrawsListsCodeAndStrongText(): void
    {
        $text = "Only the sales of one\nexisting dwelling.\n\n- Under 5 sales, prices are `null`:\n  `sales` stays.\n- **No** Moselle.\n\nA <script> stays text.";

        self::assertSame(
            '<p>Only the sales of one existing dwelling.</p>'
            .'<ul><li>Under 5 sales, prices are <code>null</code>: <code>sales</code> stays.</li><li><strong>No</strong> Moselle.</li></ul>'
            .'<p>A &lt;script&gt; stays text.</p>',
            Prose::html($text),
        );
        self::assertSame('', Prose::html(null));
    }
}
