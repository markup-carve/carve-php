<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text that a renderer places in a line block, and a heading below level six whose first line writes nothing in
 * `renderDiff()` (markup-carve/carve#8656).
 */
final class RendererLeftovers8656Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function chosenFallbacks(): array
    {
        return [
            'wiki with a class' => [':wiki[| x]{.k}', '<span class="k"> x</span>'],
            'wiki' => [':wiki[| x]', ' x'],
            'a value that is no color' => [':color[ nope]{.k}', '<span class="k"> nope</span>'],
            'cite' => [':cite[ a]{.k}', '<span class="k"> a</span>'],
        ];
    }

    /**
     * C2-X-035: the output the node has without a renderer.
     */
    #[DataProvider('chosenFallbacks')]
    public function testAChosenFallbackDoesNotLeadTheLine(string $line, string $html): void
    {
        self::assertSame(self::lineBlock($html), self::rendered($line, true));
        self::assertSame(self::lineBlock($html), self::rendered($line, false));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function runs(): array
    {
        return [
            'content of a renderer' => [':spoiler[ x]', '<span class="spoiler"> x</span>'],
            'content behind text' => ['a :spoiler[ x]', 'a <span class="spoiler"> x</span>'],
            'wide runs and the lead' => [
                '  :spoiler[a  b]  c', '&nbsp;&nbsp;<span class="spoiler">a&nbsp;&nbsp;b</span>&nbsp;&nbsp;c',
            ],
            'the lead behind a renderer that writes nothing' => [':wiki[|]  a', '&nbsp;&nbsp;a'],
        ];
    }

    /**
     * C2-H-043.
     */
    #[DataProvider('runs')]
    public function testTheOtherRunsOfTheLineAreKept(string $line, string $html): void
    {
        self::assertSame(self::lineBlock($html), self::rendered($line, true));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function headings(): array
    {
        return [
            'a first line that writes nothing' => [
                "====== `x`{=tex}\n       *New*\n",
                "<del class=\"carve-diff\">\n  <p>p</p>\n</del>\n<section id=\"New\">\n  <ins class=\"carve-diff\">\n"
                . "    <div role=\"heading\" aria-level=\"7\">\n<strong>New</strong></div>\n  </ins>\n</section>",
            ],
            'two lines that write nothing' => [
                "====== `x`{=tex}\n       `y`{=tex}\n       *a*\n", "aria-level=\"7\">\n\n<strong>a</strong></div>\n  </ins>",
            ],
            'a raw div left open' => ["====== `x`{=tex}\n       `<div>`{=html}\n", "aria-level=\"7\">\n<div></div>\n  </ins>"],
            'a raw div closed in the line' => ["====== a `</div>`{=html} c\n       *b*\n", "\n<strong>b</strong></div>\n  </ins>"],
            'a balanced raw div that ends a line' => [
                "====== a `<div>y</div>`{=html}\n       *b*\n", "</div>\n<strong>b</strong></div>\n  </ins>",
            ],
            'a div that starts with raw HTML' => [
                "{role=heading aria-level=7}\n:::\n``` =html\nabc\n```\n\n*b*\n:::\n",
                "\nabc\n    <p><strong>b</strong></p>\n  </div>\n</ins>",
            ],
            'a raw heading div' => ["====== `<div role=\"heading\">y</div>`{=html}\n", "y</div></div>\n  </ins>"],
            'a div with the same attributes' => [
                "{role=heading aria-level=7}\n:::\n*b*\n:::\n",
                "  <div role=\"heading\" aria-level=\"7\">\n    <p><strong>b</strong></p>\n  </div>\n</ins>",
            ],
            'an empty div with the same attributes' => [
                "{role=heading aria-level=7}\n:::\n:::\n", "  <div role=\"heading\" aria-level=\"7\">\n\n  </div>\n</ins>",
            ],
        ];
    }

    /**
     * C2-H-005: a line break inside inline content has no indent.
     */
    #[DataProvider('headings')]
    public function testAHeadingInADiffKeepsItsLinesUnindented(string $source, string $html): void
    {
        $diff = Carve::renderDiff(Carve::parse("p\n"), Carve::parse($source), Opts::of(['headingShift' => 1, 'rawHtml' => true]));

        self::assertStringContainsString($html, $diff);
    }

    /**
     * An index counts an attribute of a term as it is written, and none that is dropped.
     */
    public function testAnIndexCountsTheWrittenAttributes(): void
    {
        $names = ['carve.index', 'carve.indexTerm'];
        $options = Opts::of(['extensions' => $names, 'renderers' => array_fill_keys($names, 'standard')]);
        $indexes = str_repeat("\n::: index\n:::\n", 200);
        $html = Carve::render(':index[[a]{data-v="' . str_repeat('&', 12000) . "\"}]\n{$indexes}", $options);
        $dropped = Carve::render(':index[[a]{data-marker=' . str_repeat('v', 12000) . "}]\n{$indexes}", $options);

        self::assertLessThan(1100000, strlen($html));
        self::assertSame(200, substr_count($dropped, 'class="index-backref"'));
    }

    private static function rendered(string $line, bool $renderers): string
    {
        $names = ['carve.wiki', 'carve.colorSwatch', 'carve.cite', 'carve.spoiler'];

        return Carve::render("::: |\n{$line}\n:::\n", Opts::of([
            'extensions' => $names,
            'renderers' => $renderers ? array_fill_keys($names, 'standard') : [],
        ]));
    }

    private static function lineBlock(string $html): string
    {
        return "<div class=\"line-block\">\n  <p>{$html}</p>\n</div>";
    }
}
