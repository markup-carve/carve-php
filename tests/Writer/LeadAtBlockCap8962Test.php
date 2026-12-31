<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-190, C2-W-166 (carve#8962): a marker that no longer fits below the containers around its line is text, and takes no
 * backslash.
 */
final class LeadAtBlockCap8962Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function forms(): iterable
    {
        $items = str_repeat('- ', 99);

        yield 'list marker in a div' => [":::\n" . $items . "- - x\n", ":::\n" . $items . "- - x\n:::\n"];
        yield 'ordered marker in a div' => [":::\n" . $items . "1. x\n", ":::\n" . $items . "1. x\n:::\n"];
        yield 'list marker in a quote' => ['> ' . $items . "- x\n", '> ' . $items . "- x\n"];
        yield 'quote marker below a div and a quote' => [":::\n> " . $items . "> x\n", ":::\n> " . $items . "> x\n:::\n"];
        yield 'list marker in the item above it' => [
            "- a\n\n  > " . str_repeat('- ', 98) . "- x\n",
            "- a\n\n  > " . str_repeat('- ', 98) . "- x\n",
        ];

        yield 'escaped marker that would be text' => [":::\n" . $items . "\\- x\n", ":::\n" . $items . "- x\n:::\n"];
        yield 'escaped quote marker that still fits' => [":::\n" . $items . "\\> x\n", ":::\n" . $items . "\\> x\n:::\n"];
        yield 'escaped marker that still fits' => [
            ":::\n" . str_repeat('- ', 98) . "\\- x\n",
            ":::\n" . str_repeat('- ', 98) . "\\- x\n:::\n",
        ];

        yield 'escaped heading at the cap' => [":::\n" . $items . "\\# x\n", ":::\n" . $items . "\\# x\n:::\n"];
    }

    #[DataProvider('forms')]
    public function testEscapesOnlyAMarkerThatFits(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
        $again = Carve::formatWithDiagnostics($expected);
        self::assertSame([$expected, []], [$again->source, $again->diagnostics]);
        self::assertSame(Carve::render($source), Carve::render($expected));
    }
}
