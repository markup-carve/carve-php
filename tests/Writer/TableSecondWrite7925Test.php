<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-003, C2-W-088, C2-W-166: a table with a loss takes the escapes that a second format gives it (carve-php#7925).
 */
final class TableSecondWrite7925Test extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private const CAPTION = ['caption' => ['type' => 'caption', 'children' => []]];

    /**
     * @return iterable<string, array{list<list<string>>, string}>
     */
    public static function rows(): iterable
    {
        yield 'a pair of backticks' => [[['`c`', 'b']], "| \\`c\\` | b |\n"];
        yield 'an underscore beside backticks' => [[['_u_', '`c`']], "| \\_u_ | \\`c\\` |\n"];
        yield 'two rows' => [[['`c`', 'b'], ['a', '`d`']], "| \\`c\\` | b |\n| a | \\`d\\` |\n"];
        yield 'one backtick' => [[['`x', 'b']], "| `x | b |\n"];
        yield 'plain texts' => [[['a', 'b']], "| a | b |\n"];
    }

    /**
     * @param list<list<string>> $rows
     * @param string $source
     */
    #[DataProvider('rows')]
    public function testTheSecondWriteIsTheFirst(array $rows, string $source): void
    {
        self::assertWritten($source, self::table($rows), []);
        self::assertWritten($source, self::CAPTION + self::table($rows), ['/children/0/caption']);

        $feet = self::table($rows);
        $foot = ['type' => 'table_foot', 'children' => [self::row(['a', 'b'])]];
        array_push($feet['children'], $foot, $foot);
        $written = self::written($feet)->source;
        self::assertSame("{footer-rows=2}\n" . $source . "| a | b |\n| a | b |\n", $written);
        self::assertSame($written, Carve::format($written));
    }

    public function testAQuotedTableKeepsItsPrefix(): void
    {
        $table = self::CAPTION + self::table([['`c`', 'b']]);

        self::assertWritten(
            "> | \\`c\\` | b |\n",
            ['type' => 'block_quote', 'children' => [$table]],
            ['/children/0/children/0/caption'],
        );
    }

    public function testAnAlignedTableStaysAligned(): void
    {
        $table = self::table([['`c`', '{x']]);
        $foot = ['type' => 'table_foot', 'children' => [self::row(['a', 'b'])]];
        array_push($table['children'], $foot, $foot);
        $document = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]];
        $written = (new Writer())->writeWithDiagnostics($document, null, ['alignTables' => true]);

        self::assertSame("{footer-rows=2}\n| \\`c\\` | {x |\n| a     | b  |\n| a     | b  |\n", $written->source);
        self::assertSame($written->source, Carve::format($written->source, new Options(alignTables: true)));
    }

    /**
     * CC-9371, CC-9422: these first writes are given by the specification.
     */
    public function testTheEscapesStandBehindALineComment(): void
    {
        $table = self::table([['`c`', 'b']]);
        array_unshift($table['children'], ['type' => 'comment', 'form' => 'line', 'value' => 'c']);
        $written = self::written($table);

        self::assertSame("%% c\n| \\`c\\` | b |\n", $written->source);
    }

    /**
     * @param string $source
     * @param array<string, mixed> $block
     * @param list<string> $paths
     */
    private static function assertWritten(string $source, array $block, array $paths): void
    {
        $written = self::written($block);

        self::assertSame($source, $written->source);
        self::assertSame($source, Carve::format($written->source));
        self::assertSame($paths, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics));
    }

    /**
     * @param array<string, mixed> $block
     */
    private static function written(array $block): WriteResult
    {
        return (new Writer())->writeWithDiagnostics(['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]]);
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return array{type: string, columns: list<array<string, string>>, children: list<array<string, mixed>>}
     */
    private static function table(array $rows): array
    {
        return [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => [['type' => 'table_body', 'children' => array_map(self::row(...), $rows)]],
        ];
    }

    /**
     * @param list<string> $texts
     *
     * @return array<string, mixed>
     */
    private static function row(array $texts): array
    {
        return [

            'type' => 'table_row',
            'children' => array_map(static fn (string $text): array => [
                'type' => 'table_cell',
                'header' => false,
                'children' => [['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => $text]]]],
            ], $texts),
        ];
    }
}
