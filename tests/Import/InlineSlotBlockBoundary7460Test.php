<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-012 and C2-M-014 keep the content of former blocks apart in inline content.
 */
final class InlineSlotBlockBoundary7460Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function blocks(): array
    {
        return [
            'list' => ['<ul><li>A</li><li>B</li></ul>', 'A B'],
            'nested list' => ['<ul><li>A<ul><li>B</li><li>C</li></ul></li><li>D</li></ul>', 'A B C D'],
            'quote' => ['<blockquote><p>A</p><p>B</p></blockquote>', 'A B'],
            'div' => ['<div>A<p>B</p>C</div>', 'A B C'],
            'description list' => ['<dl><dt>A</dt><dd>B</dd></dl>', 'A B'],
            'table' => ['<table><tr><td>A</td><td>B</td></tr><tr><td>C</td></tr></table>', 'A B C'],
            'strong runs' => ['<ul><li><b>A</b></li><li><b>B</b></li></ul>', '*A* *B*'],
            'empty items' => ['<ul><li></li><li>B</li><li></li><li>C</li></ul>', 'B C'],
            'rules' => ['<div><hr><p>A</p><hr><p>B</p></div>', 'A B'],
        ];
    }

    #[DataProvider('blocks')]
    public function testWriterSeparatesNestedBlocks(string $html, string $text): void
    {
        $figure = '<figure><img src=i alt=x><figcaption>' . $html . '</figcaption></figure>';
        self::assertSame("![x](i)\n^ " . $text . "\n", Carve::importDocument($figure)->source);
        $cell = '<table><tr><td>' . $html . '</td></tr></table>';
        self::assertSame('| ' . $text . " |\n", Carve::importDocument($cell)->source);
    }

    public function testTableCaption(): void
    {
        $html = '<table><caption>Legend<ul><li>A one</li><li>B two</li></ul></caption><tr><td>x</td></tr></table>';
        self::assertSame("| x |\n^ Legend A one B two\n", Carve::importDocument($html)->source);
    }

    public function testBracedCommentBetweenBlocksStays(): void
    {
        $text = static fn (string $value): array => ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $value]]];
        $quote = [
            'type' => 'block_quote',
            'children' => [$text('A'), ['type' => 'comment', 'form' => 'braced', 'value' => 'k'], $text('B')],
        ];
        $image = [
            'type' => 'paragraph',
            'role' => 'image',
            'children' => [['type' => 'image', 'src' => 'i', 'alt' => 'x']],
            'caption' => ['type' => 'caption', 'children' => [$quote]],
        ];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$image]];
        self::assertSame("![x](i)\n^ A {% k %} B\n", Carve::writeWithDiagnostics(Opts::doc($tree))->source);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function folded(): array
    {
        return [
            ['<dl><dt><p>A</p><p>B</p></dt><dd>x</dd></dl>', ":: [A]{} [B]{}\n: x\n"],
            ['<h2>T<div>A</div>U</h2>', "== T [A]{} U\n"],
            ['<h2>T<hr>U</h2>', "== T U\n"],
            ['<a href=u><div>A</div><div>B</div></a>', "[[A]{} [B]{}](u)\n"],
            ['<a href=u>A<div> B</div></a>', "[A[ B]{}](u)\n"],
            ['<p>foo<meta itemprop=x>bar</p>', "foobar\n"],
            ['<p>a<b>b</b>c</p>', "a{*b*}c\n"],
        ];
    }

    #[DataProvider('folded')]
    public function testImporterSeparatesFoldedBlocks(string $html, string $source): void
    {
        self::assertSame($source, Carve::importDocument($html)->source);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function foldedInHeading(): array
    {
        return [
            ['<h2><p>A</p> <p>B</p></h2>', "== [A]{} [B]{}\n"],
            ['<h2>T<br><p>B</p></h2>', "== T\\\n   [B]{}\n"],
            ['<h2><table><tr><td>A</td><td>B</td></tr></table></h2>', "== [[[[A]{} [B]{}]{}]{}]{}\n"],
            ['<h2><em>A </em><p>B</p></h2>', "== {/A /}[B]{}\n"],
        ];
    }

    #[DataProvider('foldedInHeading')]
    public function testImporterSeparatesFoldedBlocksInHeading(string $html, string $source): void
    {
        if (!HtmlParser::html5()) {
            self::markTestSkipped('The libxml parser closes a heading before a paragraph or a table');
        }
        self::assertSame($source, Carve::importDocument($html)->source);
    }
}
