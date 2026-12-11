<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockLineFeed7411Test extends TestCase
{
    /**
     * The opening line-block carrier.
     *
     * @var string
     */
    private const OPEN = '<div class="line-block" data-carve-line-block="">';

    public function testStanzaEndLineFeedIsRemovedAndReported(): void
    {
        $html = self::OPEN . "<p>z\n</p></div>";

        self::assertSame("::: |\nz\n:::\n", Carve::importDocument($html)->source);
        self::assertSame([['import-whitespace-normalized', '#text', 52, 54]], self::entries($html));
    }

    public function testSpacesBeforeStanzaEndLineFeedKeepTheirEntry(): void
    {
        $entry = ['import-whitespace-normalized', '#text', 52, 55];

        self::assertSame([$entry, $entry], self::entries(self::OPEN . "<p>z \n</p></div>"));
    }

    public function testLineFeedInsideStanzaEndsTheLine(): void
    {
        $html = self::OPEN . "<p>z\ny</p></div>";

        self::assertSame("::: |\nz\ny\n:::\n", Carve::importDocument($html)->source);
        self::assertSame([], self::entries($html));
    }

    public function testLineFeedsAroundBreaksReadAsInParagraph(): void
    {
        self::assertSame("::: |\na\nb\n:::\n", Carve::importDocument(self::OPEN . "<p>a\n<br>b</p></div>")->source);
        self::assertSame("::: |\nz\nb\n:::\n", Carve::importDocument(self::OPEN . "<p>\n  z<br>\n  b\n</p></div>")->source);
        // A render writes `<br>` and a line feed, which stays unreported (CC-2168, CC-2171).
        self::assertSame([], self::entries(self::OPEN . "<p>a<br>\n<br>\nb</p></div>"));
    }

    public function testStanzaVariantsImportWithoutWriterLoss(): void
    {
        $leads = ['', 'z', 'a b', '&nbsp;z', '<em>e</em>'];
        $seps = ["\n", " \n", "\n ", "\n\n", "\r\n", '<br>', "<br>\n", "\n<br>", ' <br>', '<br><!--c-->', '<!--c-->', '<wbr>'];
        $mids = ['', 'y', 'q r'];
        $frames = [['', ''], ['<p>s</p>', ''], ['', "\n<p>s</p>"]];
        $count = 0;
        foreach ($leads as $lead) {
            foreach ($seps as $first) {
                foreach ($mids as $mid) {
                    foreach ($seps as $second) {
                        [$before, $after] = $frames[$count++ % 3];
                        $html = self::OPEN . $before . '<p>' . $lead . $first . $mid . $second . '</p>' . $after . '</div>';
                        $codes = array_column(self::entries($html), 0);

                        self::assertNotContains('structure-unspellable', $codes, $html);
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(1500, $count);
    }

    /**
     * @return array<array{string, string|null, int, int}>
     */
    private static function entries(string $html): array
    {
        return array_map(
            static fn ($entry): array => [$entry->code->value, $entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset],
            Carve::importDocument($html)->diagnostics,
        );
    }
}
