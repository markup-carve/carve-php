<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7433: an escaped backtick before a code span with a pipe in a header cell.
 */
final class WriterHeaderCellBacktick7433Test extends TestCase
{
    /**
     * @var string
     */
    private const CELL = '\\``a|b`';

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        $cell = self::CELL;

        return [
            'one cell' => ["|= $cell |\n"],
            'a body below' => ["|= $cell |\n| x |\n"],
            'the last header cell' => ["|= c |= $cell |\n| x | y |\n"],
            'the first header cell' => ["|= $cell |= d |\n| x | y |\n"],
            'the second head row' => ["|= c |\n|= $cell |\n| x |\n"],
            'head and body' => ["|= $cell |\n| $cell |\n"],
            'an aligned cell' => ["|={>} $cell |\n"],
            'a quote' => ["> |= $cell |\n> | x |\n"],
            'a list item' => ["- |= $cell |\n  | x |\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testKeepsTheEscape(string $source): void
    {
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame($source, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
