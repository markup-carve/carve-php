<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-076, C2-X-055: an index or reference entry keeps the attributes of an extension it copies, but not a second id
 * (markup-carve/carve#8632).
 */
final class CopiedExtensionAttributes8632Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function entries(): array
    {
        $index = "\n\n::: index\n:::\n";

        return [
            // EXT-174 of the shared cases.
            'class of an index term' => [
                'A :index[:foo[cat]{#c .k}] here.' . $index,
                '<li><span class="ext-foo k">cat</span> <a href="#idx-cat-1" class="index-backref" aria-label="Back to cat">↩</a></li>',
            ],
            'keys and language of an index term' => [
                ':index[:foo[cat]{a=b lang=de}]' . $index, '<li><span class="ext-foo" a="b" lang="de">cat</span> ',
            ],
            'id of a span in an index term' => [':index[[abc]{#abc}]' . $index, '<li><span>abc</span> '],
            'nested ids in an index term' => [
                ':index[:foo[*x*{#x .y}]{#z}]' . $index, '<li><span class="ext-foo"><strong class="y">x</strong></span> ',
            ],
            'attributes of a qualified extension in an index term' => [
                ':index[:spoiler[x]{.k}]' . $index, '<li><span class="k">x</span> ',
            ],
            'attributes in a reference' => [
                ":cite[a]\n\n::: references\n:: a\n: :foo[abc]{.c}\n:::\n", '<li id="ref-a"><span class="ext-foo c">abc</span></li>',
            ],
            'id of a description that two terms share' => [
                ":cite[a]\n\n::: references\n:: a\n:: b\n: :foo[abc]{#q .c}\n:::\n",
                "<li id=\"ref-a\"><span id=\"q\" class=\"ext-foo c\">abc</span></li>\n    "
                . '<li id="ref-b"><span class="ext-foo c">abc</span></li>',
            ],
        ];
    }

    #[DataProvider('entries')]
    public function testTheEntryKeepsTheAttributes(string $source, string $html): void
    {
        $names = ['carve.index', 'carve.indexTerm', 'carve.cite', 'carve.spoiler'];
        $result = Carve::renderWithDiagnostics($source, Opts::of([
            'extensions' => $names,
            'renderers' => array_fill_keys($names, 'standard'),
        ]));

        self::assertStringContainsString($html, $result->html);
        self::assertSame([], $result->diagnostics);
    }
}
