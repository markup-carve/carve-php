<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: a new row takes back the report of a loss only where the source holds what the report names.
 */
final class TableLossPlaces7918Test extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private const BREAK = ['type' => 'soft_break'];

    /**
     * The row `live()` as the source has to spell it.
     *
     * @var string
     */
    private const LIVE = '| \`x\` | ` |';

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function code(string $value): array
    {
        return ['type' => 'code', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function comment(string $value): array
    {
        return ['type' => 'comment', 'form' => 'line', 'value' => $value];
    }

    /**
     * @param array<array<string, mixed>> $content
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function cell(array $content, array $fields = []): array
    {
        return ['type' => 'table_cell', 'header' => false] + $fields + [
            'children' => [
                ['type' => 'cell_paragraph', 'children' => $content],
            ],
        ];
    }

    /**
     * @param array<string, mixed> ...$cells
     *
     * @return array<string, mixed>
     */
    private static function row(array ...$cells): array
    {
        return ['type' => 'table_row', 'children' => $cells];
    }

    /**
     * A row that the first write leaves without its escapes when it stands beside a loss.
     *
     * @return array<string, mixed>
     */
    private static function live(): array
    {
        return self::row(self::cell([self::text('`x`')]), self::cell([self::text('`')]));
    }

    /**
     * @param array<string, mixed> ...$rows
     *
     * @return array<string, mixed>
     */
    private static function body(array ...$rows): array
    {
        return ['type' => 'table_body', 'children' => $rows];
    }

    /**
     * @param array<array<string, mixed>> $groups
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function table(array $groups, array $fields = []): array
    {
        return $fields + [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => $groups,
        ];
    }

    /**
     * @param array<array<string, mixed>> $content
     *
     * @return array<string, mixed>
     */
    private static function caption(array $content): array
    {
        return ['type' => 'caption', 'children' => [['type' => 'paragraph', 'children' => $content]]];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string>}>
     */
    public static function frames(): iterable
    {
        $live = self::LIVE . "\n";
        $body = self::body(self::live());
        $foot = ['type' => 'table_foot', 'children' => []];
        $code = self::body(self::row(self::cell([self::code('x')]), self::cell([self::text('`')])));
        $scoped = self::row(self::cell([self::text('`x`')], ['scope' => 'row']), self::cell([self::text('`')]));

        yield 'an empty caption' => [
            self::table([$body], ['caption' => ['type' => 'caption', 'children' => []]]),
            $live,
            ['structure-unspellable /caption'],
        ];

        yield 'a code span in the caption' => [
            self::table([$body], ['caption' => self::caption([self::code('a'), self::code('b')])]),
            $live . "^ `ab`\n",
            ['structure-unspellable /caption/children/0/children/1'],
        ];

        yield 'a line feed in the caption' => [
            self::table([$body], ['caption' => self::caption([self::text("a\nb")])]),
            $live . "^ a\n  b\n",
            ['field-unspellable /caption/children/0/children/0/value'],
        ];

        yield 'a third column' => [
            self::table([$body], ['columns' => array_fill(0, 3, ['type' => 'table_column'])]),
            $live,
            ['field-unspellable /columns'],
        ];

        yield 'an empty foot' => [
            self::table([$body, $foot]),
            "{footer-rows=0}\n" . $live,
            ['structure-unspellable /children/1'],
        ];

        yield 'a comment in front of the rows' => [
            self::table([self::comment('c'), $body]),
            "%% c\n" . $live,
            ['structure-unspellable '],
        ];

        yield 'a comment in front of the rows beside a loss in one' => [
            self::table(
                [
                    self::comment('c'),
                    self::body(self::live(), self::row(self::cell([self::text('p'), self::BREAK, self::text('q')]), self::cell([]))),
                ],
            ),
            "%% c\n" . $live . "| p q | |\n",
            [
                'structure-unspellable ',
                'structure-unspellable /children/1/children/1/children/0/children/0/children/1',
            ],
        ];

        yield 'a comment in front of rows without a repair' => [
            self::table([self::comment('c'), $code]),
            "%% c\n| `x` | ` |\n",
            ['structure-unspellable '],
        ];

        yield 'a blank at the end of a comment' => [
            self::table([$body, self::comment('a ')]),
            $live . "%% a\n",
            ['field-unspellable /children/1/value'],
        ];

        yield 'the scope of a cell' => [
            self::table([self::body($scoped)]),
            $live,
            ['field-unspellable /children/0/children/0/children/0/scope'],
        ];
    }

    /**
     * @param array<string, mixed> $table
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('frames')]
    public function testALossOutsideTheRowsKeepsItsReport(array $table, string $source, array $losses): void
    {
        self::assertWritten($source, '/children/0', $losses, $table);
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function cells(): iterable
    {
        $mention = ['type' => 'mention', 'kind' => 'user', 'target' => 'me'];
        $image = ['type' => 'image', 'src' => 'u', 'alt' => "a\nb"];

        yield 'the attributes of a mention' => [[$mention + ['attrs' => ['id' => 'z']]], '@me', ['field-unspellable /0/attrs']];
        yield 'the language of a mention' => [[$mention + ['lang' => 'de']], '@me', ['field-unspellable /0/lang']];
        yield 'the direction of a tag' => [
            [['type' => 'tag', 'name' => 't', 'dir' => 'rtl']],
            '#t',
            ['field-unspellable /0/dir'],
        ];

        yield 'a line feed in an alt text' => [[$image], '![a b](u)', ['field-unspellable /0/alt']];
        yield 'a soft break alone' => [[self::BREAK], '', ['structure-unspellable /0']];
        yield 'a comment in front of a text' => [
            [self::comment('z'), self::text('t')],
            '%% zt',
            ['field-unspellable /0/value', 'field-unspellable /1/value'],
        ];
    }

    /**
     * @param array<array<string, mixed>> $content
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('cells')]
    public function testALossInACellIsReportedAlone(array $content, string $source, array $losses): void
    {
        $table = self::table([self::body(self::live(), self::row(self::cell($content), self::cell([self::text('w')])))]);
        $second = $source === '' ? '| | w |' : "| $source | w |";
        $content = '/children/0/children/1/children/0/children/0/children';

        self::assertWritten(self::LIVE . "\n$second\n", '/children/0' . $content, $losses, $table);

        $reference = ['type' => 'footnote_ref', 'namespace' => 'footnote', 'key' => 'n', 'number' => 1];
        self::assertWritten(
            "a[^n]\n\n[^n]: " . self::LIVE . "\n  $second\n",
            '/children/1/children/0' . $content,
            $losses,
            ['type' => 'paragraph', 'children' => [self::text('a'), $reference]],
            ['type' => 'footnote', 'namespace' => 'footnote', 'key' => 'n', 'children' => [$table]],
        );
    }

    public function testARowWrittenAgainLosesTheBlankAtItsStartWithAReport(): void
    {
        $row = self::live();
        $row['children'][] = self::cell([self::text(' a')]);
        $row['children'][] = self::cell([self::text('p'), self::BREAK, self::text('q')]);
        $cells = '/children/0/children/0/children/0/children';
        self::assertWritten(
            self::LIVE . " a | p q |\n",
            $cells,
            ['field-unspellable /2/children/0/children/0/value', 'structure-unspellable /3/children/0/children/1'],
            self::table([self::body($row)], ['columns' => array_fill(0, 4, ['type' => 'table_column'])]),
        );
    }

    public function testARowWrittenAgainKeepsTheAttributesThatItsSourceHolds(): void
    {
        $attrs = ['id' => 'r', 'classes' => ['a b'], 'keyValues' => [['k', "l\nm"]]];
        $losses = ['field-unspellable /attrs'];
        $cells = [self::cell([self::text('`x`')]), self::cell([self::text('`')])];
        $row = '/children/0/children/0/children/0';

        $attributed = [...$cells[0], 'attrs' => $attrs];
        $source = "|{#r .a .b k=\"l m\"} \\`x\\` | ` |\n";
        self::assertWritten($source, "$row/children/0", $losses, self::table([self::body(self::row($attributed, $cells[1]))]));

        $source = "| \\`x\\` | ` |{#r .a .b k=\"l m\"}\n";
        self::assertWritten($source, $row, $losses, self::table([self::body([...self::row(...$cells), 'attrs' => $attrs])]));
    }

    public function testAnAlignedTableWithALostFieldIsWrittenAsItsSecondWrite(): void
    {
        $strong = ['type' => 'strong', 'children' => [self::text('b')], 'dir' => 'rtl'];
        $table = self::table([self::body(self::row(self::cell([$strong]), self::cell([self::text(' `a`')])))]);
        $options = ['alignTables' => true];
        $source = (new Writer())->writeWithDiagnostics(self::document($table), null, $options)->source;

        self::assertSame("| *b* | \\`a\\` |\n", $source);
        self::assertSame($source, (new Writer())->writeWithDiagnostics(Carve::parse($source), null, $options)->source);
    }

    public function testASecondWriteOfABlankCellIsTheSame(): void
    {
        $table = self::table([self::body(self::row(self::cell([self::BREAK]), self::cell([self::text('w')])))]);
        $source = (new Writer())->writeWithDiagnostics(self::document($table))->source;

        self::assertSame("| | w |\n", $source);
        self::assertSame($source, Carve::writeWithDiagnostics(Carve::parse($source))->source);
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array<string, mixed>
     */
    private static function document(array ...$blocks): array
    {
        return ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
    }

    /**
     * @param string $source
     * @param string $path The path in front of each of `$losses`.
     * @param array<string> $losses
     * @param array<string, mixed> ...$blocks
     */
    private static function assertWritten(string $source, string $path, array $losses, array ...$blocks): void
    {
        $result = (new Writer())->writeWithDiagnostics(self::document(...$blocks));

        self::assertSame($source, $result->source);
        self::assertSame(
            array_map(static fn (string $loss): string => str_replace(' ', " $path", $loss), $losses),
            array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }
}
