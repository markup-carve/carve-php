<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockInlineLineEnd7425Test extends TestCase
{
    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('stanzas')]
    public function testSplitsAnInlineElementAtTheLineEnd(string $html, string $source, array $codes = []): void
    {
        $result = self::read($html);

        self::assertSame("::: |\n" . $source . "\n:::\n", $result->source);
        self::assertSame($codes, array_column($result->diagnostics, 'code'));
    }

    /**
     * @return array<array{0: string, 1: string, 2?: array<string>}>
     */
    public static function stanzas(): array
    {
        return [
            ["<em>a\nb</em>", "/a/\n/b/"],
            ['<em>a<br>b</em>', "/a/\n/b/"],
            ["<em>a\n</em>b", "/a/\nb"],
            ["x <em>a<br>\nb</em> y", "x /a/\n/b/ y", ['import-whitespace-normalized']],
            ["<em id=\"i\" class=\"c\">a\nb</em>", "/a/{#i .c}\n/b/{.c}"],
            ['<em id="i"><br>a<br>b</em>', "\\\n/a/{#i}\n/b/"],
            ['<a href="u" title="t" id="i">a<br>b</a>', "[a](u \"t\"){#i}\n[b](u \"t\")"],
            ["<em><strong id=\"k\">a\nb<br>c</strong>\nd</em> e", "/*a*{#k}/\n/*b*/\n/*c*/\n/d/ e"],
            ['a<span id="x"><br></span>b', "a[]{#x}\nb"],
            ['a<em><br></em>b', "a\nb"],
            ['a<em id="x"><br></em>b', "a\nb", ['import-structure-repaired']],
            ['a<em>b<br></em>', 'a{/b/}\\'],
            ['<em>a<br class="z">b</em>', "/a/\n/b/", ['import-attribute-dropped']],
        ];
    }

    public function testReportsAReferenceFormThatTheSplitTextNoLongerSpellsOnce(): void
    {
        $result = self::read("<a href=\"/u\" data-carve-ref=\"a b\" data-carve-ref-collapsed=\"\">a\nb</a>");

        self::assertSame("::: |\n[a][a b]\n[b][a b]\n:::\n\n[a b]: /u\n", $result->source);
        self::assertSame(['import-carrier-ignored'], array_column($result->diagnostics, 'code'));
    }

    public function testKeepsTheFormOfTheCopyThatStillSpellsIt(): void
    {
        $result = self::read("<a href=\"/u\" data-carve-ref=\"b\" data-carve-ref-collapsed=\"\">a\nb</a>");

        self::assertSame("::: |\n[a][b]\n[b][]\n:::\n\n[b]: /u\n", $result->source);
    }

    public function testReportsARemovedLineFeedAtItsOwnText(): void
    {
        $html = self::stanza("<em>\n<u>b</u>\nc</em>");
        $result = Carve::importDocument($html);

        self::assertSame("::: |\n/{_b_}/\n/c/\n:::\n", $result->source);
        self::assertSame([strpos($html, "\n")], array_column(array_column($result->diagnostics, 'range'), 'startOffset'));
    }

    public function testLeavesElementsOutsideAStanzaWhole(): void
    {
        $html = self::stanza("<em>a\nb</em>") . "<p><em>a\nb</em></p>";

        self::assertSame("::: |\n/a/\n/b/\n:::\n\n/a\nb/\n", Carve::importDocument($html)->source);
    }

    public function testCountsTheCopiesAgainstMaxNodes(): void
    {
        $html = self::stanza('<em>' . str_repeat("a\n", 50) . 'b</em>');
        self::assertNotSame('', Carve::importDocument($html, Opts::of(['maxNodes' => 1000]))->source);

        $this->expectException(ImportLimitError::class);
        Carve::importDocument($html, Opts::of(['maxNodes' => 20]));
    }

    public function testNestedVariantsAreNeverRefused(): void
    {
        $tags = [
            ['<em>', '</em>'],
            ['<strong id="i" class="c">', '</strong>'],
            ['<a href="u">', '</a>'],
            ['<span lang="de">', '</span>'],
            ['<kbd>', '</kbd>'],
            ['<em><del>', '</del></em>'],
        ];
        $frames = [['', ''], ['x ', ' y'], ['x<br>', '<br>y'], ["x\n", "\ny"]];
        $count = 0;
        foreach ($tags as [$open, $close]) {
            foreach (self::bodies() as $body) {
                foreach ($frames as [$before, $after]) {
                    $html = $before . $open . $body . $close . $after;
                    self::assertNotContains('structure-unspellable', array_column(self::read($html)->diagnostics, 'code'), $html);
                    $count++;
                }
            }
        }
        self::assertSame(1440, $count);
    }

    /**
     * @return array<string>
     */
    private static function bodies(): array
    {
        $bodies = [];
        foreach (["\n", '<br>', "<br>\n", "\n<br>", '<br><br>'] as $end) {
            foreach (['', 'a', 'a&nbsp;&nbsp;', '<code>c</code>'] as $head) {
                foreach (['', 'b', "<u>b</u>\nc"] as $tail) {
                    $bodies[] = $head . $end . $tail;
                }
            }
        }

        return $bodies;
    }

    private static function stanza(string $html): string
    {
        return '<div class="line-block" data-carve-line-block=""><p>' . $html . '</p></div>';
    }

    private static function read(string $html): ImportResult
    {
        return Carve::importDocument(self::stanza($html));
    }
}
