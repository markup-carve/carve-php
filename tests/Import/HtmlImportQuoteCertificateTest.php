<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Quoted text in imported paragraphs and tables keeps the writer's canonical spelling.
 */
final class HtmlImportQuoteCertificateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'paragraph' => [
            '<p>The section "Library" and "Commands".</p>',
            "The section \\\"Library\\\" and \\\"Commands\\\".\n",
        ];

        yield 'equals beside a quoted word' => [
            '<p>"q" ==</p>',
            "\\\"q\\\" ==\n",
        ];

        yield 'underline equals beside quotes' => [
            '<p><u>==</u> "x"</p>',
            "{_\\==_} \\\"x\\\"\n",
        ];

        yield 'underline operator beside quotes' => [
            '<p><u>a=b</u> "x"</p>',
            "{_a\\=b_} \\\"x\\\"\n",
        ];

        yield 'table' => [
            '<table><tr><th>Title</th></tr><tr><td>The "Library" command</td></tr></table>',
            "|= Title |\n| The \\\"Library\\\" command |\n",
        ];
    }

    #[DataProvider('sources')]
    public function testCanonicalSource(string $html, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($html)->source);
    }
}
