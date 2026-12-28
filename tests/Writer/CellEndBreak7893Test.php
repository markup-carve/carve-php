<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: a text beside a soft break at the edge of its cell keeps its escapes, or its loss is reported
 * beside that of the break.
 */
final class CellEndBreak7893Test extends TestCase
{
    /**
     * @var string
     */
    private const CELL = '/children/0/children/0/children/0/children/';

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<array<array<string, mixed>>> ...$rows
     *
     * @return array<string, mixed>
     */
    private static function table(array ...$rows): array
    {
        $cell = static fn (array $children): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => $children],
            ],
        ];
        $row = static fn (array $cells): array => ['type' => 'table_row', 'children' => array_map($cell, $cells)];

        return [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => array_fill(0, count($rows[0]), ['type' => 'table_column']),
                    'children' => [
                        ['type' => 'table_body', 'children' => array_map($row, $rows)],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, array<array<string, mixed>>, string}>
     */
    public static function rows(): iterable
    {
        $code = ['type' => 'code', 'value' => 'v'];
        $note = [self::text('`c` ^[n]')];

        yield 'a superscript with a code span' => [
            $note,
            [
                ['type' => 'superscript', 'children' => [self::text('a_b_'), $code]],
            ],
            "| \\`c\\` ^\\[n] | {^a_b_`v`^} |\n",
        ];

        yield 'a code span' => [$note, [$code], "| \\`c\\` ^\\[n] | `v` |\n"];
        yield 'a plain text' => [$note, [self::text('p')], "| \\`c` ^\\[n]  | p |\n"];
        yield 'a text that needs every escape' => [
            [self::text('``[z](u)`c`')],
            [self::text('_p~s~')],
            "| \\`\\`\\[z\\]\\(u\\)\\`c\\` | _p~s~ |\n",
        ];
    }

    /**
     * @param array<array<string, mixed>> $first
     * @param array<array<string, mixed>> $second
     * @param string $source
     */
    #[DataProvider('rows')]
    public function testTheTextStaysTextAndOnlyTheBreakIsReported(array $first, array $second, string $source): void
    {
        $result = (new Writer())->writeWithDiagnostics(self::table([[...$first, ['type' => 'soft_break']], $second]));
        self::assertSame($source, $result->source);
        self::assertSame([self::CELL . '0/children/0/children/1'], self::paths($result->diagnostics));

        $plain = (new Writer())->writeWithDiagnostics(self::table([$first, $second]));
        self::assertSame([], $plain->diagnostics);
        self::assertSame(Carve::render($plain->source), Carve::render($result->source));
    }

    public function testABreakThatStartsACellMovesNoPath(): void
    {
        $break = ['type' => 'soft_break'];
        $code = ['type' => 'code', 'value' => 'v'];
        $caps = ['type' => 'small_caps', 'children' => [self::text('s')]];
        $result = (new Writer())->writeWithDiagnostics(self::table([[$break, self::text('`c` ^[n]'), $caps, $break], [$code]]));
        self::assertStringContainsString('\\`c\\` ^\\[n]', $result->source);
        self::assertSame(
            [self::CELL . '0/children/0/children/0', self::CELL . '0/children/0/children/2', self::CELL . '0/children/0/children/3'],
            self::paths($result->diagnostics),
        );
    }

    public function testASpanMarkStaysText(): void
    {
        $result = (new Writer())->writeWithDiagnostics(self::table([[self::text('x')], [self::text('<'), ['type' => 'soft_break']]]));
        self::assertSame("| x | \\< |\n", $result->source);
        self::assertSame([self::CELL . '1/children/0/children/1'], self::paths($result->diagnostics));
    }

    public function testACellThatNoEscapeKeepsIsReportedBesideTheBreak(): void
    {
        $link = ['type' => 'link', 'href' => 'a`b', 'children' => [self::text('x')]];
        $code = ['type' => 'code', 'value' => 'x|y'];
        $alone = (new Writer())->writeWithDiagnostics(self::table([[$link], [$code]]));
        $broken = (new Writer())->writeWithDiagnostics(self::table([[$link, ['type' => 'soft_break']], [$code]]));

        self::assertNotSame([], $alone->diagnostics);
        self::assertSame([], array_diff(self::paths($alone->diagnostics), self::paths($broken->diagnostics)));
        self::assertContains(self::CELL . '0/children/0/children/1', self::paths($broken->diagnostics));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>}>
     */
    public static function endings(): iterable
    {
        yield 'a blank' => [[self::text(' ')]];
        yield 'an empty text' => [[self::text('')]];
        yield 'a hard break' => [[['type' => 'hard_break']]];
    }

    /**
     * @param array<array<string, mixed>> $ending
     */
    #[DataProvider('endings')]
    public function testNodesWithoutContentBehindTheBreakChangeNothing(array $ending): void
    {
        $code = ['type' => 'code', 'value' => 'v'];
        $first = [self::text('`c` ^[n]'), ['type' => 'soft_break'], ...$ending];
        $result = (new Writer())->writeWithDiagnostics(self::table([$first, [$code]]));
        self::assertStringStartsWith('| \\`c\\` ^\\[n]', $result->source);
        self::assertSame([self::CELL . '0/children/0/children/1'], self::paths($result->diagnostics));
    }

    public function testALossOutsideOfTheTableHidesNoBreak(): void
    {
        $tree = self::table([[self::text('`c` ^[n]'), ['type' => 'soft_break']], [['type' => 'code', 'value' => 'v']]]);
        $tree['children'][] = ['type' => 'paragraph', 'children' => [['type' => 'math', 'display' => false, 'value' => "a\n\nb"]]];
        $result = (new Writer())->writeWithDiagnostics($tree);
        self::assertStringStartsWith("| \\`c\\` ^\\[n] | `v` |\n", $result->source);
        self::assertSame([self::CELL . '0/children/0/children/1', '/children/1/children/0'], self::paths($result->diagnostics));
    }

    public function testTheLayoutOfTheOtherBlocksStays(): void
    {
        $parsed = Carve::parseWithLayout("1. a\n1. b\n\n| t | q |\n");
        $tree = json_decode(Carve::encodeTree($parsed->tree), true);
        $table = self::table([[self::text('`c` ^[n]'), ['type' => 'soft_break']], [['type' => 'code', 'value' => 'v']]]);
        $tree['children'][1] = $table['children'][0];
        $result = (new Writer())->writeWithDiagnostics($tree, $parsed->layout);
        self::assertSame("1. a\n2. b\n\n| \\`c\\` ^\\[n] | `v` |\n", $result->source);
    }

    public function testABreakInAnExtensionWithASourceIsNotReported(): void
    {
        $table = self::table([[self::text('p'), ['type' => 'soft_break']], [self::text('q')]])['children'][0];
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => ['body']]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'x.y',
                    'version' => '1',
                    'children' => [$table],
                    'fallback' => [$table],
                    'source' => ['form' => 'fence', 'name' => 'x.y', 'body' => "hi\n"],
                ],
                ['type' => 'paragraph', 'children' => [['type' => 'small_caps', 'children' => [self::text('s')]]]],
            ],
        ];
        $result = (new Writer())->writeWithDiagnostics($tree);
        self::assertSame("```x.y\nhi\n```\n\ns\n", $result->source);
        self::assertSame(['/children/1/children/0'], self::paths($result->diagnostics));
    }

    public function testTheWrittenFallbackOfAnExtensionKeepsItsEscapes(): void
    {
        $table = self::table([[self::text('`c` ^[n]'), ['type' => 'soft_break']], [['type' => 'code', 'value' => 'v']]])['children'][0];
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => ['body']]],
            'children' => [
                ['type' => 'block_extension', 'name' => 'x.y', 'version' => '1', 'children' => [$table], 'fallback' => [$table]],
            ],
        ];
        $result = (new Writer())->writeWithDiagnostics($tree);
        self::assertSame("| \\`c\\` ^\\[n] | `v` |\n", $result->source);
        self::assertSame(
            ['/children/0', '/children/0/fallback' . substr(self::CELL, strlen('/children')) . '0/children/0/children/1'],
            self::paths($result->diagnostics),
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string|null>
     */
    private static function paths(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $entry): ?string => $entry->path, $diagnostics);
    }
}
