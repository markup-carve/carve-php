<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-146 escapes a leading pipe only in text the writer spelled; restored text keeps its authored bytes (C2-W-088).
 */
final class AuthoredPipeEscape7658Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function restored(): array
    {
        return [
            'arrow after the pipe line' => ["| a\n\\---->\n", "| a\n\\---->\n"],
            'heading' => ["= x\n  | \\---->\n", "= x\n  | \\---->\n"],
            'list item' => ["- ^ \\---->\n| a", "- ^ \\---->\n  | a\n"],
            'task item' => ["- [x] | a\n  ^ \\---->", "- [x] | a\n  ^ \\---->\n"],
            'later group' => ["p\n\n| a\n\\---->\n", "p\n\n| a\n\\---->\n"],
            'beside an escaped pipe' => ["^ \\---->\n\\| b\n| a", "^ \\---->\n\\| b\n| a\n"],
            'line of a line block' => ["::: |\n| \\---->\n:::\n", "::: |\n| \\---->\n:::\n"],
            'caption' => ["| a |\n^ x\n  | \\---->\n", "| a |\n^ x\n  | \\---->\n"],
        ];
    }

    #[DataProvider('restored')]
    public function testRestoredPipeStaysBare(string $source, string $expected): void
    {
        $this->assertFormat($source, $expected);
        self::assertContains(DiagnosticCode::TableShapedParagraph->value, $this->lintCodes($expected));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function written(): array
    {
        return [
            'paragraph beside a restored one' => ["| a\n\\---->\n\n| b\n", "| a\n\\---->\n\n\\| b\n"],
            'paragraph after a restored arrow' => ["\\====>\n\n| a\n", "\\====>\n\n\\| a\n"],
            'line of a line block' => ["::: |\n| a\n:::\n", "::: |\n\\| a\n:::\n"],
            'line beside a restored one' => ["::: |\n| \\---->\n| b\n:::\n", "::: |\n| \\---->\n\\| b\n:::\n"],
            'caption' => ["| a |\n^ x\n  | b\n", "| a |\n^ x\n  \\| b\n"],
            // carve#8606: the line stands below a span with a line feed.
            'below a code span' => ["`\n>`*[\n|*[^\n{]|", "`\n>`*[\n\\|*[^{]|\n"],
            'below a code span in a quote' => ["> `\n> >`*[\n|*[^\n{]|", "> `\n> >`*[\n> \\|*[^{]|\n"],
            'below a math span' => ['$' . "`\nx`*[\n|*[^\n{]|", '$' . "`\nx`*[\n\\|*[^{]|\n"],
            'below a full reference' => [
                "[x\n| abc][ k]\n`\n>`*[\n|*[^\n{]|\n\n[k]: /u\n",
                "[x\n| abc][ k]\n`\n>`*[\n\\|*[^{]|\n\n[k]: /u\n",
            ],
        ];
    }

    #[DataProvider('written')]
    public function testWrittenPipeIsEscaped(string $source, string $expected): void
    {
        $this->assertFormat($source, $expected);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function authoredEscapes(): array
    {
        return [
            'paragraph' => ["\\| \\---->\n"],
            'line of a line block' => ["::: |\n\\| \\---->\n:::\n"],
            'caption' => ["| a |\n^ x\n  \\| \\---->\n"],
        ];
    }

    #[DataProvider('authoredEscapes')]
    public function testAuthoredEscapeStaysAndLintsClean(string $source): void
    {
        $this->assertFormat($source, $source);
        self::assertNotContains(DiagnosticCode::TableShapedParagraph->value, $this->lintCodes($source));
    }

    private function assertFormat(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
        self::assertSame($expected, Carve::format($expected));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }

    /**
     * @return array<string>
     */
    private function lintCodes(string $source): array
    {
        return array_map(static fn (Diagnostic $finding): string => $finding->code->value, Carve::lint($source));
    }
}
