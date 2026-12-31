<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-166: a brace behind a node with attributes (C2-I-036) takes no backslash where no attribute block forms, also where
 * the block would read on into a node of more than one line.
 */
final class BraceBehindHostTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        $quotes = str_repeat('> ', 35) . '>';

        yield 'the text of the fuzz run' => ["/``a``{`\n" . $quotes . "`-}/\n", "/`a`{`\n" . $quotes . "`-}/\n"];
        yield 'code of two lines' => ["/`a`{`x\ny`}/\n", "/`a`{`x\ny`}/\n"];
        yield 'a strong' => ["*`a`{`x\ny`}*\n", "*`a`{`x\ny`}*\n"];
        yield 'a braced pair' => ["{_`a`{`x\ny`}_}\n", "{_`a`{`x\ny`}_}\n"];
        yield 'a link' => ["/[a](u){`x\ny`}/\n", "/[a](u){`x\ny`}/\n"];
        yield 'a class before the code' => ["/`a`{.b `x\ny`}/\n", "/`a`{.b `x\ny`}/\n"];
        yield 'a whole block keeps its backslash' => ["/`a`\\{.b}`x\ny`/\n", "/`a`\\{.b}`x\ny`/\n"];
        yield 'a raw suffix keeps its backslash' => ["/`a`\\{=html}`x\ny`/\n", "/`a`\\{=html}`x\ny`/\n"];
    }

    #[DataProvider('sources')]
    public function testOnlyAFormedBlockIsEscaped(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame($expected, $result->source);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, Carve::format($expected));
    }
}
