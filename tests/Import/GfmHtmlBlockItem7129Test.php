<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7129: an HTML block that interrupts a tight list item paragraph stays a raw block of the item, as 0.1 read
// it. Cases from carve-js main import/test/gfm-html-block-item-7129.test.ts and hub.test.ts; bytes match carve-js main.
final class GfmHtmlBlockItem7129Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function blockProvider(): array
    {
        return [
            'div after item text' => ['gfm', "- text\n  <div>\n\nA\n", "- text\n\n  ```=html\n  <div>\n  ```\n\nA\n"],
            'table between items' => [
                'gfm',
                "1. a\n   <table><tr><td>x</td></tr></table>\n2. b\n",
                ". a\n\n  ```=html\n  <table><tr><td>x</td></tr></table>\n  ```\n. b\n",
            ],
            'two-line block, gfm' => ['gfm', "- a\n  <div>\n  x\n- b\n", "- a\n\n  ```=html\n  <div>\n  x\n  ```\n- b\n"],
            'two-line block, markdown' => ['markdown', "- a\n  <div>\n  x\n- b\n", "- a\n\n  ```=html\n  <div>\n  x\n  ```\n- b\n"],
            'comment, markdown' => ['markdown', "- a\n  <!--x-->\n- b\n", "- a\n\n  ```=html\n  <!--x-->\n  ```\n- b\n"],
            'inline comment stays inline' => ['gfm', "- a <!--x--> b\n", "- a `<!--x-->`{=html} b\n"],
        ];
    }

    #[DataProvider('blockProvider')]
    public function testBlockStaysABlock(string $from, string $markdown, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => $from]))->source);
    }

    public function testBothSpellingsAreTheSameTightList(): void
    {
        $source = Carve::importDocument("- text\n  <div>\n\nA\n", ...Opts::import(['from' => 'gfm']))->source;

        $this->assertSame(
            Carve::render("- text\n  ```=html\n  <div>\n  ```\n\nA\n", ...Opts::render(['rawHtml' => true])),
            Carve::render($source, ...Opts::render(['rawHtml' => true])),
        );
        $this->assertSame(
            "<ul>\n  <li>text\n<div>\n  </li>\n</ul>\n<p>A</p>",
            Carve::render($source, ...Opts::render(['rawHtml' => true])),
        );
    }
}
