<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotLazyRefusedAttribute6503Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lines(): iterable
    {
        yield 'description' => [": term\n\n  para\n{.é}\n", ":: term\n: para\n  \\{.é}\n"];
        yield 'nested list' => [": t\n\n  - li\n{.é}\n", ":: t\n: - li\n    \\{.é}\n"];
        yield 'quote' => ["> : t\n>\n>   para\n> {.é}\n", "> :: t\n> : para\n>   \\{.é}\n"];
        yield 'item' => ["- : t\n\n    para\n  {.é}\n", "- :: t\n  : para\n    \\{.é}\n"];

        yield 'valid group ends the paragraph' => [
            "- outer\n\n  - inner\n  {.c}\n{.é}\n",
            "- outer\n  - inner\n\n\\{.é}\n",
        ];

        yield 'unclosed comment starts outside' => [
            ": t\n\n  para\n{% hello\n",
            ":: t\n: para\n\n{% hello\n",
        ];

        yield 'unclosed group stays in lazy quote' => [
            "> foo\n{.a\nx\n",
            "> foo\n> \\{.a\n> x\n",
        ];

        yield 'quote ends before a following group opener' => [
            "> : t\n>\n>   para\n{.é}\n{.a\n}\n",
            "> :: t\n> : para\n>   \\{.é}\n\n\\{.a\n}\n",
        ];
    }

    #[DataProvider('lines')]
    public function testRefusedGroupContinuesOwnedParagraph(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
