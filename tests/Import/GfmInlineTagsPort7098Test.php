<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

// Port of carve-js import/test/gfm-7098.test.ts (carve#7098).
final class GfmInlineTagsPort7098Test extends TestCase
{
    public function testKnownInlineTagsMapAsInZeroOne(): void
    {
        $this->assertSame("foo \\A *hi*\n", self::fromGfm("foo \\A <b>hi</b>\n"));
        $this->assertSame("[word]{abbr=NATO}\n", self::fromGfm("<abbr title=\"NATO\">word</abbr>\n"));
        $this->assertSame("{_z_}\\/y/\n", self::fromGfm("<u>z</u>/y/\n"));
    }

    public function testUnmatchedInlineTagsStayRaw(): void
    {
        $this->assertSame("a `</b>`{=html} close\n", self::fromGfm("a </b> close\n"));
        $this->assertSame("a `<b>`{=html}open\n", self::fromGfm("a <b>open\n"));
    }

    public function testTagsDoNotPairAcrossTableCells(): void
    {
        $this->assertSame("|= `<b>`{=html}x |= y`</b>`{=html} |\n", self::fromGfm("| <b>x | y</b> |\n|---|---|\n"));
    }

    public function testKnownTagsInParagraphsAndContainers(): void
    {
        for ($index = 0; $index < 1000; $index++) {
            $tag = $index % 2 === 0 ? 'b' : 'u';
            $prefix = ['', '> ', '- '][$index % 3];
            $input = "{$prefix}a{$index} <{$tag}>x{$index}</{$tag}>\n";
            $source = self::fromGfm($input);
            $this->assertStringNotContainsString('{=html}', $source, $input);
            $html = $tag === 'b' ? "<strong>x{$index}</strong>" : "<u>x{$index}</u>";
            $this->assertStringContainsString($html, Carve::render($source), $input);
        }
    }

    public function testMarkdownKeepsTheRawRoute(): void
    {
        $markdown = Carve::importDocument("foo <b>hi</b>\n\n<!-- c -->\n", ...Opts::import(['from' => 'markdown']))->source;

        $this->assertSame("foo `<b>`{=html}hi`</b>`{=html}\n\n```=html\n<!-- c -->\n```\n", $markdown);
    }

    private static function fromGfm(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }
}
