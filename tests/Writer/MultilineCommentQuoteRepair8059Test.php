<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-003, C2-W-059, C2-W-088 (carve#8059, carve#8068): the authored fallback keeps the canonical space before the
 * closer of a multiline braced comment, so a second format pass writes the same bytes.
 */
final class MultilineCommentQuoteRepair8059Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function shapes(): array
    {
        return [
            'two quotes' => [
                "> > {%\n%}`\n> >`=\\`\\`}\\`}`",
                "> > {%\n> >  %}`\n> > >`\\=\\`\\`\\}\\`\\}\\`\n",
            ],
            'one quote' => ["> {%\n%}`\n> `=\\`\\`}\\`}", "> {%\n>  %}`\n> `=``}`}\n"],
            'top level' => ["{%\n%}`\n`=\\`\\`}\\`}", "{%\n %}`\n`=``}`}\n"],
            'list item' => [". \\`{%\n%}\\`\\`}`", ". \\`{%\n   %}\\`\\`}`\n"],
            'quote in a list' => [
                "- > {%\n%}`\n  >`=\\`\\`}\\`}`",
                "- > {%\n  >  %}`\n  > >`\\=\\`\\`\\}\\`\\}\\`\n",
            ],
            'quote in an ordered list' => [
                "1. > {%\nx\n %}`\n   >`=\\`\\`}\\`}`",
                "1. > {%\n   > x\n   >  %}`\n   > >`\\=\\`\\`\\}\\`\\}\\`\n",
            ],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return array_map(fn (array $shape): array => [$shape[0]], self::shapes());
    }

    #[DataProvider('shapes')]
    public function testFormatsTwiceToTheSameBytes(string $source, string $expected): void
    {
        $first = Carve::formatWithDiagnostics($source);
        $second = Carve::formatWithDiagnostics($first->source);

        $this->assertSame($expected, $first->source);
        $this->assertSame($expected, $second->source);
        $this->assertSame([], $first->diagnostics);
        $this->assertSame([], $second->diagnostics);
    }

    #[DataProvider('sources')]
    public function testNormalizeFormatsTwiceToTheSameBytes(string $source): void
    {
        $options = Opts::of(['normalize' => true]);
        $first = Carve::formatWithDiagnostics($source, $options);
        $second = Carve::formatWithDiagnostics($first->source, $options);

        $this->assertSame($first->source, $second->source);
        $this->assertSame([], $second->diagnostics);
    }
}
