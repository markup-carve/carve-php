<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotTerminalHardBreak7494Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'paragraph' => ["foo\\\n", "foo\\\n"],
            'without final newline' => ['foo\\', "foo\\\n"],
            'list item' => ["- foo\\\n", "- foo\\\n"],
            'quote' => ["> foo\\\n", "> foo\\\n"],
            'heading' => ["# h\\\n", "= h\\\n"],
            'following paragraph' => ["foo\\\n\nbar\n", "foo\\\n\nbar\n"],
        ];
    }

    #[DataProvider('examples')]
    public function testTerminalHardBreakSurvivesDjotImport(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
