<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A code span reads across a link's brackets into its tail, whose backticks stand bare: a backtick of the link text
 * that a tail backtick would close takes the backslash (C2-W-088). A tail backtick opens no span once the link forms.
 * The outputs are carve-js main's.
 */
final class LinkTailBacktickTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string|null, string, string}>
     */
    public static function links(): array
    {
        return [
            'tick in the destination' => ['a`d', 'http://a.b/`c', null, ' y', 'x [a\\`d](http://a.b/`c) y'],
            'tick in the title' => ['a`d', '/u', 't`t', ' y', 'x [a\\`d](/u "t`t") y'],
            'two ticks and text behind' => ['a`d', '/``c', null, '`', 'x [a\\`d](/``c)\\`'],
            'run of two' => ['a``d', 'http://a.b/`c', null, '``', 'x [a\\`\\`d](http://a.b/`c)\\``'],
            'no tick in the text' => ['ab', 'http://a.b/`c', null, ' a`b`c', 'x [ab](http://a.b/`c) a\\`b\\`c'],
            'title tick then text' => ['ab', '/u', 't`t', ' a`b`c', 'x [ab](/u "t`t") a\\`b\\`c'],
        ];
    }

    #[DataProvider('links')]
    public function testWritesWhatReadsBack(string $text, string $href, ?string $title, string $after, string $expected): void
    {
        $link = ['type' => 'link', 'children' => [['type' => 'text', 'value' => $text]], 'href' => $href];
        if ($title !== null) {
            $link['tooltip'] = $title;
        }
        $tree = [
            'type' => 'document',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'x '],
                        $link,
                        ['type' => 'text', 'value' => $after],
                    ],
                ],
            ],
        ];

        $this->assertSame($expected . "\n", Carve::writeWithDiagnostics(WriterTree::document($tree))->source);
        // The importer's own trees are written without the read-back check.
        $this->assertSame($expected . "\n", Writer::writeWithDiagnostics($tree, readsSupplied: false)->source);
    }

    public function testLinkTextBeforeARawSpan(): void
    {
        $tree = [
            'type' => 'document',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'link', 'children' => [['type' => 'text', 'value' => 'a`q']], 'href' => '/u'],
                        ['type' => 'raw_inline', 'format' => 'html', 'value' => '<b>'],
                    ],
                ],
            ],
        ];

        $this->assertSame("[a\\`q](/u)`<b>`{=html}\n", Writer::writeWithDiagnostics($tree, readsSupplied: false)->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function autolinks(): array
    {
        return [
            'tick behind' => ["<http://foo.bar.`baz>`\n", "[http://foo.bar.\\`baz](http://foo.bar.`baz)\\`\n"],
            'text behind' => ["x <http://a.b/`c> y\n", "x [http://a.b/\\`c](http://a.b/`c) y\n"],
            'code span behind' => ["<http://a.b/`c>`d`\n", "[http://a.b/\\`c](http://a.b/`c)`d`\n"],
            'raw span behind' => ["<http://foo.bar.`baz><b>\n", "[http://foo.bar.\\`baz](http://foo.bar.`baz)`<b>`{=html}\n"],
        ];
    }

    #[DataProvider('autolinks')]
    public function testGfmAngleAutolink(string $input, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
