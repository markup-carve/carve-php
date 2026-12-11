<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * carve#7384: whitespace removed at the end of a line-block stanza is reported at its text node.
 */
final class HtmlLineBlockStanzaEnd7384Test extends TestCase
{
    /**
     * The opening line-block carrier.
     *
     * @var string
     */
    private const OPEN = '<div class="line-block" data-carve-line-block="">';

    public function testReportsWhitespaceRemovedAtTheEndOfAStanza(): void
    {
        $html = self::OPEN . '<p>z </p></div>';

        self::assertSame("::: |\nz\n:::\n", Carve::importDocument($html)->source);
        self::assertSame([['#text', 52, 54]], self::normalized($html));
    }

    public function testKeepsNoBreakSpacesFormFeedsSpanEdgesAndLinesBeforeABreakUnreported(): void
    {
        $bodies = [
            'z&nbsp;&nbsp;', 'z&#12;', 'z<em>x </em>', 'z <br>b', 'z <br> ', 'z&nbsp;', '&nbsp;', '&nbsp;&nbsp;',
            'x<br>&nbsp;&nbsp;',
        ];
        foreach ($bodies as $body) {
            self::assertSame([], self::normalized(self::OPEN . '<p>' . $body . '</p></div>'), $body);
        }
    }

    public function testReportsTheStanzaEndTextNodeAcrossVariants(): void
    {
        $leads = ['z', 'a b', 'x<br>z', 'ä', '&nbsp;z', '', '&nbsp;&nbsp;', '&nbsp;'];
        $tails = [' ', '  ', "\t", " \t ", '&nbsp; '];
        $joins = ['', '<!--c-->', '<picture>q</picture>', '<em>e</em>'];
        $stanzas = [['', ''], ['<p>s</p>', ''], ['', '<p>s</p>']];
        for ($index = 0; $index < 1000; $index++) {
            $lead = $leads[$index % 8];
            $tail = $tails[intdiv($index, 8) % 5];
            $join = $joins[intdiv($index, 40) % 4];
            [$before, $after] = $stanzas[intdiv($index, 160) % 3];
            $shift = str_repeat('y', intdiv($index, 480) % 3);
            $head = self::OPEN . $before . '<p>' . $shift . $lead . $join;
            $html = $head . $tail . '</p>' . $after . '</div>';

            self::assertDoesNotMatchRegularExpression('/[ \t]\n/', Carve::importDocument($html)->source, $html);
            // The range is the whole text node that holds the tail: everything after the last tag.
            $start = (int)strrpos($head, '>') + 1;
            self::assertSame([['#text', $start, strlen($head . $tail)]], self::normalized($html), $html);
        }
    }

    /**
     * @return array<array{string|null, int, int}>
     */
    private static function normalized(string $html): array
    {
        $entries = array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized',
        );

        return array_values(array_map(
            static fn ($diagnostic): array => [$diagnostic->foreignType, $diagnostic->range?->startOffset, $diagnostic->range?->endOffset],
            $entries,
        ));
    }
}
