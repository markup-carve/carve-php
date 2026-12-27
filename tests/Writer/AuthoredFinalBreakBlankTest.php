<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-022, C2-W-079, C2-W-088: a block that `fmt` keeps as authored ends its last hard break with the backslash alone.
 */
final class AuthoredFinalBreakBlankTest extends TestCase
{
    /**
     * A text that only its authored source spells.
     *
     * @var string
     */
    private const TEXT = '^[a\][\]\]`]`[^][]\][b](u)[^][]';

    #[DataProvider('sources')]
    public function testNoBlankFollowsTheBackslash(string $source, string $expected): void
    {
        $written = Carve::formatWithDiagnostics($source);

        $this->assertSame($expected, $written->source);
        $this->assertSame([], $written->diagnostics);
        $this->assertSame($expected, Carve::format($expected));
        $this->assertTrue(TreeEquality::equal(self::tree($source), self::tree($expected)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        $text = self::TEXT;

        yield 'indented line behind a comment, CR LF' => ["^[ %%c] d\n $text\\ \r\n", "^[ %%c] d\n$text\\\n"];
        yield 'paragraph' => ["$text\\ \n", "$text\\\n"];
        yield 'quote' => ["> $text\\ \n", "> $text\\\n"];
        yield 'item with a tab' => ["- $text\\\t\n", "- $text\\\n"];
        yield 'heading' => ["= $text\\ \n", "= $text\\\n"];
        yield 'footnote' => ["[^n]: $text\\ \n", "[^n]: $text\\\n"];
        yield 'before another block' => ["> $text\\ \n\nb\n", "> $text\\\n\nb\n"];
        yield 'break inside the paragraph' => ["> $text\\ \n> z\n", "> $text\\\n> z\n"];
        yield 'blank of a code span' => ["> $text`a\\ \n> b`\\ \n", "> $text`a\\ \nb`\\\n"];
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
    }
}
