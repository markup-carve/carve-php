<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-024, C2-W-033, C2-W-088: only the lazy line that leaves out a quote mark keeps its source prefix, so the div
 * around it takes its closer.
 */
final class LazyLineInDiv8666Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'top level' => ["::: foo\n> - [\n- ][]\n", "::: foo\n> - [\n- ][]\n:::\n"],
            'list item' => ["- ::: foo\n  > - [\n  - ][]\n- b\n", "- ::: foo\n  > - [\n  - ][]\n  :::\n- b\n"],
            'quote' => ["> ::: foo\n> > - [\n> - ][]\n", "> ::: foo\n> > - [\n> - ][]\n> :::\n"],
            'line with all its marks' => ["::: foo\n> - [\n> x\n- ][]\n", "::: foo\n> - [\n>   x\n- ][]\n:::\n"],
            'two quotes' => [
                "> ::::: foo\n> > - [\n> - ][]\n> > - [\n> - ][]\n",
                "> ::: foo\n> > - [\n> - ][]\n> > - [\n> - ][]\n> :::\n",
            ],
        ];
    }

    #[DataProvider('sources')]
    public function testClosesTheDiv(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
        self::assertSame(Carve::render($source), Carve::render($expected));
        self::assertSame([], Carve::formatWithDiagnostics($expected)->diagnostics);
    }
}
