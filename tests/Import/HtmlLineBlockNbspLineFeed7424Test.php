<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockNbspLineFeed7424Test extends TestCase
{
    /**
     * The opening line-block carrier.
     *
     * @var string
     */
    private const OPEN = '<div class="line-block" data-carve-line-block="">';

    public function testNoBreakSpaceRunBeforeLineFeedKeepsItsHardBreak(): void
    {
        $result = Carve::importDocument(self::OPEN . "<p>a&nbsp;&nbsp;\nb</p></div>");

        self::assertSame("::: |\na  \\\nb\n:::\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testRunAtStanzaEndStaysDropped(): void
    {
        self::assertSame("::: |\na\n:::\n", Carve::importDocument(self::OPEN . '<p>a&nbsp;&nbsp;</p></div>')->source);
    }

    public function testLineFeedAndBreakReadAlikeAfterNoBreakSpaceRun(): void
    {
        $heads = ['a', 'a b', '<em>e</em>', '<em>e&nbsp;&nbsp;</em>', 'x<br>a', '&nbsp;&nbsp;a', '<code>c</code>', 'a&nbsp;'];
        $runs = ['&nbsp;&nbsp;', '&nbsp;&nbsp;&nbsp;', '&nbsp;', "\u{A0}\u{A0}"];
        $tails = ['b', '<strong>b</strong>', "b&nbsp;&nbsp;\nc", 'b<br>c', '&nbsp;&nbsp;b', '<!--c-->b', "b\n"];
        $count = 0;
        foreach ($heads as $head) {
            foreach ($runs as $run) {
                foreach ($tails as $tail) {
                    foreach ([['', ''], ['<blockquote>', '</blockquote>']] as [$open, $close]) {
                        $before = $open . self::OPEN . '<p>' . $head . $run;
                        $after = $tail . '</p></div>' . $close;
                        $lineFeed = Carve::importDocument($before . "\n" . $after);

                        self::assertSame(Carve::importDocument($before . '<br>' . $after)->source, $lineFeed->source, $before);
                        self::assertNotContains('structure-unspellable', array_column($lineFeed->diagnostics, 'code'), $before);
                        $count++;
                    }
                }
            }
        }
        self::assertSame(448, $count);
    }
}
