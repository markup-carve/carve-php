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
    }

    #[DataProvider('cases')]
    public function testDivParagraphsUseListTightness(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
