<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-146: a leading text pipe takes its backslash in text that the writer keeps as authored.
 */
final class AuthoredPipeEscape7658Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'quote' => ["> `\n> >`*[\n|*[^\n{]|", "> `\n> >`*[\n> \\|*[^\n> {]|\n"],
            'paragraph' => ["`\n>`*[\n|*[^\n{]|", "`\n>`*[\n\\|*[^\n{]|\n"],
            'text of a full reference stays' => [
                "[x\n| abc][ k]\n`\n>`*[\n|*[^\n{]|\n\n[k]: /u\n",
                "[x\n| abc][ k]\n`\n>`*[\n\\|*[^\n{]|\n\n[k]: /u\n",
            ],
            'list item' => ["- ^ \\---->\n| a", "- ^ \\---->\n  \\| a\n"],
            'task item' => ["- [x] | a\n  ^ \\---->", "- [x] \\| a\n  ^ \\---->\n"],
            'later group' => ["p\n\n| a\n\\---->\n", "p\n\n\\| a\n\\---->\n"],
            'two groups' => ["| a\n\\---->\n\n| b\n", "\\| a\n\\---->\n\n\\| b\n"],
            'escaped pipe stays' => ["^ \\---->\n\\| b\n| a", "^ \\---->\n\\| b\n\\| a\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testLeadingPipeIsEscaped(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
        self::assertSame($expected, Carve::format($expected));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }
}
