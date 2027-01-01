<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotTightListDiv6504Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'two plain paragraphs' => [
            "- ::: w\n  a\n\n  more\n  :::\n",
            "- ::: w\n  a\n  more\n  :::\n",
        ];

        yield 'quote around the list' => [
            "> - ::: w\n>   a\n>\n>   more\n>   :::\n",
            "> - ::: w\n>   a\n>   more\n>   :::\n",
        ];

        yield 'attributed second paragraph keeps its wrapper' => [
            "- ::: w\n  a\n\n  {.a}\n  more\n  :::\n",
            "- ::: w\n  a\n\n  {.a}\n  more\n  :::\n",
        ];

        yield 'blank after div spaces the list' => [
            "- ::: w\n  a\n  :::\n\n- b\n",
            "- ::: w\n  a\n  :::\n\n- b\n",
        ];

        // C2-M-012, C2-H-186: a raw span is inline content of a paragraph, with its format and its own text.
        yield 'raw inline stays a raw inline' => [
            "- ::: w\n  `x`{=html}\n  :::\n",
            "- ::: w\n  `x`{=html}\n  :::\n",
        ];

        yield 'quoted div paragraphs also join' => [
            "- > ::: w\n  > a\n  >\n  > b\n  > :::\n",
            "- > ::: w\n  > a\n  > b\n  > :::\n",
        ];

        yield 'two images stay in one paragraph' => [
            "- ::: w\n  ![](i.png)![](j.png)\n  :::\n",
            "- ::: w\n  ![](i.png)![](j.png)\n  :::\n",
        ];
    }

    #[DataProvider('cases')]
    public function testDivParagraphsUseListTightness(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
