<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7701, CC-3277 (C2-W-088, C2-W-091): a text run of two keeps a bare backtick under the bulk candidate. Where a
 * single backtick closes it across a bracketed node, `fmt` keeps the authored block and a tree write takes the plain
 * fallback (carve#8757), as carve-js does.
 */
final class CodeAcrossCloser7701Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideAuthored(): array
    {
        return [
            'CC-3277 link' => ['``a[\\`a]()a`', '``a[\\`a]()a`' . "\n"],
            'span' => ['``a[\\`a]{.c}a`', '``a[\\`a]{.c}a`' . "\n"],
            'inline note' => ['``a^[\\`a]a`', '``a^[\\`a]a`' . "\n"],
            'mid paragraph, destination' => ['x ``a[\\`a](u)a` y', 'x ``a[\\`a](u)a` y' . "\n"],
            'code span behind' => ['``a[\\`a]() `b`', '``a[\\`a]() `b`' . "\n"],
            'two single ticks in the content' => ['``a[a\\`b\\`]()', '``a[a\\`b\\`]()' . "\n"],
            'heading keeps its written marker' => ['# ``a[\\`a]()a`', '= ``a[\\`a]()a`' . "\n"],
            'run of two behind the link' => ['[\\`a]() `` b \\`c', '[\\`a]() `` b \\`c' . "\n"],
        ];
    }

    #[DataProvider('provideAuthored')]
    public function testFormatKeepsTheAuthoredBlock(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideRepairedInTree(): array
    {
        return [
            'link' => ['``a[\\`a]()a`', '\\`\\`a[\\`a]()a\\`' . "\n"],
            'span' => ['``a[\\`a]{.c}a`', '\\`\\`a[\\`a]{.c}a\\`' . "\n"],
            'inline note' => ['``a^[\\`a]a`', '\\`\\`a^[\\`a]a\\`' . "\n"],
            'code span behind' => ['``a[\\`a]() `b`', '\\`\\`a[\\`a]() `b`' . "\n"],
            'link between code spans' => ['\\`\\` [http://a\\`b](u) `a` `b`', '\\`\\` [http\\:\\/\\/a\\`b](u) `a` `b`' . "\n"],
            'link that names its target' => [
                '\\`\\` [http://a\\`b](http://a`b) `a` `b`',
                '\\`\\` [http\\:\\/\\/a\\`b](http://a`b) `a` `b`' . "\n",
            ],
        ];
    }

    #[DataProvider('provideRepairedInTree')]
    public function testTreeWriteRepairsTheBlock(string $source, string $expected): void
    {
        $result = Carve::writeWithDiagnostics(Carve::decodeTree(Carve::encodeTree(Carve::parse($source))));

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
        $this->assertSame(Carve::render($source), Carve::render($result->source));
        $this->assertSame($expected, Carve::format($expected));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSpelled(): array
    {
        return [
            'CC-3276 note, semicolon stays bare' => ['^[\\` ];`', '^[\\` ];\\`' . "\n"],
            'tick glued behind a code span in the content' => ['``a[`c`\\`]()a`', '\\`\\`a[`c`\\`]()a\\`' . "\n"],
            'no run of two' => ['[\\`a]()a``', '[`a]()a``' . "\n"],
        ];
    }

    #[DataProvider('provideSpelled')]
    public function testOtherShapesKeepTheirSpelling(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
    }
}
