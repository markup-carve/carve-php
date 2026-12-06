<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

// Port of carve-js import/test/gfm-7096.test.ts (carve#7096).
final class GfmCommentsPort7096Test extends TestCase
{
    public function testACommentEndingAListKeepsTheListsApart(): void
    {
        $source = self::fromGfm("- a\n<!-- c -->\n- b\n");

        $this->assertSame("- a\n\n  %% c\n\n\n\n- b\n", $source);
        $this->assertSame("<ul>\n  <li>a</li>\n</ul>\n<ul>\n  <li>b</li>\n</ul>", Carve::render($source));
        $this->assertSame($source, Carve::format($source));
    }

    public function testACompoundHtmlBlockStaysRaw(): void
    {
        $this->assertSame("```=html\n<!-- a -->x<!-- b -->\n```\n", self::fromGfm("<!-- a -->x<!-- b -->\n"));
    }

    public function testBlockCommentsAndTightListCommentsReadAsInZeroOne(): void
    {
        for ($index = 0; $index < 1000; $index++) {
            $nested = $index % 2 === 1;
            $input = "- a{$index}\n" . ($nested ? '  ' : '') . "<!-- c{$index} -->\n- b{$index}\n";
            $source = self::fromGfm($input);
            // carve#7129: 0.1.17 writes the indented comment as a line comment of the item.
            $expected = $nested ? "- a{$index}\n  %% c{$index}\n- b{$index}\n"
                : "- a{$index}\n\n  %% c{$index}\n\n\n\n- b{$index}\n";
            $this->assertSame($expected, $source, $input);
            $this->assertStringNotContainsString("c{$index}", Carve::render($source), $input);
        }
    }

    private static function fromGfm(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
    }
}
