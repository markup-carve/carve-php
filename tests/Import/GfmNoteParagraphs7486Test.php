<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7486, carve-js#6151: GFM import of the blocks around a note. Cases from carve-js import/test/gfm-note-blocks.test.ts.
final class GfmNoteParagraphs7486Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function noteProvider(): array
    {
        return [
            'separates the paragraphs of a tight item around a note' => [
                "- a\n  [^x]: # H\n  b\n- c\n",
                "- a\n\n  b\n- c\n\n[^x]: = H\n",
            ],
            'keeps the lines of the later paragraph' => [
                "- a\n  [^x]: # H\n  b\n  d\n- c\n",
                "- a\n\n  b\n  d\n- c\n\n[^x]: = H\n",
            ],
            'separates them around several notes' => [
                "- a\n  [^x]: # H\n  [^y]: # I\n  b\n  [^z]: # J\n  d\n",
                "- a\n\n  b\n\n  d\n\n[^x]: = H\n\n[^y]: = I\n\n[^z]: = J\n",
            ],
            'separates them around a duplicate note' => [
                "- a\n  [^x]: # H\n- c\n  [^x]: # I\n  d\n",
                "- a\n- c\n\n  d\n\n[^x]: = H\n",
            ],
            'separates them in an ordered list and a quote' => [
                "> 1. a\n>    [^x]: # H\n>    b\n> 2. c\n",
                "> . a\n>\n>   b\n> . c\n\n[^x]: = H\n",
            ],
            'keeps a loose list loose' => [
                "- a\n  [^x]: # H\n\n  b\n- c\n",
                "- a\n\n  b\n\n- c\n\n[^x]: = H\n",
            ],
            'keeps a quoted loose list loose' => [
                "> - a\n>   [^x]: # H\n>\n>   b\n> - c\n",
                "> - a\n>\n>   b\n>\n> - c\n\n[^x]: = H\n",
            ],
            'separates them after a blank line' => [
                "- Para\n  [^x]: fake\n\n  \tmore\n",
                "- Para\n\n  more\n\n[^x]: fake\n",
            ],
            'leaves the next item alone' => [
                "- a\n  [^x]: # H\n- c\n",
                "- a\n- c\n\n[^x]: = H\n",
            ],
            'leaves a paragraph after a leading note alone' => [
                "- [^x]: # H\n  b\n- c\n",
                "- b\n- c\n\n[^x]: = H\n",
            ],
            'ends a nested note at the indent of the outer one' => [
                "[^o]: Outer[^x]\n\n    [^x]: > q\n    > r\n\nT[^o]\n",
                "T[^o]\n\n[^o]: Outer[^x]\n\n  > r\n\n[^x]: > q\n",
            ],
            'keeps the lines of a list after a note in a quote' => [
                "> [^x]: q\n> - r\n>   s\n",
                "> - r\n>   s\n\n[^x]: q\n",
            ],
        ];
    }

    #[DataProvider('noteProvider')]
    public function testImport(string $input, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
