<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The import writer keeps the canonical source when its first local write is already lossless, and still runs the
 * repair procedure for literal paired marks whose first spelling merely reads back.
 */
final class HtmlImportGeneratedCertificateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'literal code run' => [
            "<p>a\nb 1. item `code` {*x*}</p>",
            "a\nb 1. item \\`code` \\{\\*x*}\n",
        ];

        yield 'adjacent bracket runs' => [
            "<p>`code` <tag> a\nb [ref][]</p>",
            "\\`code\\` [ a\nb \\[ref\\]\\[\\]]{}\n",
        ];

        yield 'brace in a list followed by marker text' => [
            "<ul><li>{}\n- x</li></ul>",
            "- \\{}\n  \\- x\n",
        ];

        yield 'paired plus' => [
            '<p><del>+</del></p>',
            "{-+-}\n",
        ];
    }

    #[DataProvider('sources')]
    public function testCanonicalSource(string $html, string $expected): void
    {
        $result = Carve::importDocument($html);

        self::assertSame($expected, $result->source);
    }
}
