<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a value that a table cannot spell is reported at its own path, whatever else the table loses.
 */
final class TableLossPaths7925Test extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private const EMPTY_CAPTION = ['caption' => ['type' => 'caption', 'children' => []]];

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
     * @return array<string, mixed>
     */
    private static function pair(): array
    {
        return self::row(self::cell([self::text('a')]), self::cell([self::text('b')]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string>}>
     */
    public static function comments(): iterable
    {
        $foot = ['type' => 'table_foot', 'children' => [self::pair()]];
        $body = self::body(self::pair(), self::comment('a '), self::pair());
        $source = "| a | b |\n%% a\n| a | b |\n";
        $value = 'field-unspellable /children/0/children/1/value';

        yield 'alone' => [self::table([$body]), $source, [$value]];
        yield 'beside two feet' => [
            self::table([$body, $foot, $foot]),
            "{footer-rows=2}\n" . $source . "| a | b |\n| a | b |\n",
            [$value, 'structure-unspellable /children/1'],
        ];

        yield 'beside an empty caption' => [
            self::table([$body], self::EMPTY_CAPTION),
            $source,
            [$value, 'structure-unspellable /caption'],
        ];

        yield 'of blanks alone' => [
            self::table([self::body(self::pair(), self::comment("\t "), self::pair())], self::EMPTY_CAPTION),
            "| a | b |\n%%\n| a | b |\n",
            [$value, 'structure-unspellable /caption'],
        ];

        yield 'behind an equal one without it' => [
            self::table([self::body(self::pair(), self::comment('a'), self::comment('a '), self::pair())], self::EMPTY_CAPTION),
            "| a | b |\n%% a\n%% a\n| a | b |\n",
            ['field-unspellable /children/0/children/2/value', 'structure-unspellable /caption'],
        ];

        yield 'between the groups' => [
            self::table([self::body(self::pair()), self::comment('a ')], self::EMPTY_CAPTION),
            "| a | b |\n%% a\n",
            ['field-unspellable /children/1/value', 'structure-unspellable /caption'],
        ];

        yield 'in a group that is lost itself' => [
            self::table([self::body(self::pair(), self::comment('a ')), ['type' => 'table_foot', 'children' => []]]),
            "| a | b |\n%% a\n",
            ['structure-unspellable /children/0', $value, 'structure-unspellable /children/1'],
        ];

        yield 'none at the start' => [
            self::table([self::body(self::pair(), self::comment(' a'), self::pair())], self::EMPTY_CAPTION),
            "| a | b |\n%%  a\n| a | b |\n",
            ['structure-unspellable /caption'],
        ];
    }

    public function testACommentInFrontOfTheRowsIsReportedWithAndWithoutAnotherLoss(): void
    {
        $groups = [self::comment('c'), self::body(self::pair())];
        $source = "%% c\n| a | b |\n";

        self::assertWritten($source, ['structure-unspellable '], self::table($groups));
        self::assertWritten(
            $source,
            ['structure-unspellable /children/0', 'structure-unspellable /caption'],
            self::table($groups, self::EMPTY_CAPTION),
        );
    }

    /**
     * @param array<string, mixed> $table
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('comments')]
    public function testTheLastBlankOfACommentKeepsItsReport(array $table, string $source, array $losses): void
    {
        self::assertWritten($source, $losses, $table);
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function images(): iterable
    {
        $image = ['type' => 'image', 'src' => 'u', 'alt' => "a\nb"];
        $strong = ['type' => 'strong', 'children' => [$image]];
        $directed = $image + ['dir' => 'rtl'];

        yield 'a line feed' => [[$image], '![a b](u)', ['field-unspellable /0/alt']];
        yield 'a line feed in a mark' => [[$strong], '*![a b](u)*', ['field-unspellable /0/children/0/alt']];
        yield 'a line feed in one of two images that are written alike' => [
            [$image, self::text(' '), ['type' => 'image', 'src' => 'u', 'alt' => 'a b']],
            '![a b](u) ![a b](u)',
            ['field-unspellable /0/alt'],
        ];

        yield 'a direction as well' => [[$directed], '![a b](u)', ['field-unspellable /0/alt', 'field-unspellable /0/dir']];
        yield 'a direction as well beside a soft break' => [
            [['type' => 'soft_break'], $directed],
            ' ![a b](u)',
            ['structure-unspellable /0', 'field-unspellable /1/alt', 'field-unspellable /1/dir'],
        ];

        yield 'a soft break behind it' => [
            [$image, ['type' => 'soft_break']],
            '![a b](u) ',
            ['field-unspellable /0/alt', 'structure-unspellable /1'],
        ];

        yield 'a line feed in the destination' => [
            [['type' => 'image', 'src' => "u\nv", 'alt' => 'a']],
            '![a](u v)',
            ['structure-unspellable /0'],
        ];
    }

    /**
     * @param array<array<string, mixed>> $content
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('images')]
    public function testAnImageThatKeepsItsPlaceIsNotReportedAsLost(array $content, string $source, array $losses): void
    {
        $losses = array_map(
            static fn (string $loss): string => str_replace(' ', ' /children/0/children/0/children/0/children/0/children', $loss),
            $losses,
        );
        $body = self::body(self::row(self::cell($content), self::cell([self::text('b')])));

        self::assertWritten("| $source | b |\n", $losses, self::table([$body]));
        self::assertWritten(
            "| $source | b |\n",
            [...$losses, 'structure-unspellable /caption'],
            self::table([$body], self::EMPTY_CAPTION),
        );
    }

    public function testABlankThatACsvCellHoldsIsNotReported(): void
    {
        $row = self::row(self::cell([self::text(' a')]), self::cell([self::text('b')]));

        self::assertWritten(
            "{table header-rows=0}\n```csv\n a,b\n```\n",
            ['structure-unspellable /caption'],
            self::table([self::body($row)], self::EMPTY_CAPTION),
        );
    }

    public function testABlankThatAnAlignedCsvCellHoldsIsNotReported(): void
    {
        $row = self::row(self::cell([self::text(' a') + ['dir' => 'rtl']]), self::cell([self::text('b')]));
        $written = self::written(self::table([self::body($row)], self::EMPTY_CAPTION), ['alignTables' => true]);

        self::assertSame("{table header-rows=0}\n```csv\n a,b\n```\n", $written->source);
        self::assertSame(
            ['/children/0/children/0/children/0/children/0/children/0/children/0/dir', '/children/0/caption'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    public function testTheDirectionOfAnOmittedPairHasNoReport(): void
    {
        $pair = ['type' => 'strong', 'children' => [], 'dir' => 'rtl'];
        $row = self::row(self::cell([self::text('a'), $pair, self::text('b')]), self::cell([]));

        self::assertWritten(
            "| ab | |\n",
            ['structure-unspellable /children/0/children/0/children/0/children/0/children/1'],
            self::table([self::body($row)]),
        );
    }

    public function testACodeSpanKeepsItsAttributesBehindOneWithADirection(): void
    {
        $code = static fn (string $value, array $fields = []): array => ['type' => 'code', 'value' => $value] + $fields;
        $row = self::row(
            self::cell([$code('a', ['dir' => 'rtl']), $code('x', ['attrs' => ['id' => 'a']]), $code('z')]),
            self::cell([]),
        );

        self::assertSame("| `ax`{#a}`z` | |\n", self::written(self::table([self::body($row)]))->source);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function orders(): iterable
    {
        yield 'beside a text' => ['b', []];
        yield 'beside a comment' => ['', []];
        yield 'in an aligned table' => ['b', ['alignTables' => true]];
        yield 'beside a comment in an aligned table' => ['', ['alignTables' => true]];
    }

    /**
     * @param string $text The other cell, empty for a comment that ends in a blank.
     * @param array<string, mixed> $options
     */
    #[DataProvider('orders')]
    public function testTheFieldsOfAnImageHaveOneOrder(string $text, array $options): void
    {
        $image = ['type' => 'image', 'src' => 'u', 'alt' => "a\nb", 'dir' => 'rtl'];
        $row = self::row(self::cell([$image]), self::cell([$text === '' ? self::comment('c ') : self::text($text)]));
        $path = 'field-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/';

        self::assertSame(
            [$path . 'alt', $path . 'dir'],
            array_slice(self::losses(self::table([self::body($row)]), $options), 0, 2),
        );
    }

    /**
     * @param array<string, mixed> $table
     * @param array<string, mixed> $options
     */
    private static function written(array $table, array $options = []): WriteResult
    {
        $document = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]];

        return (new Writer())->writeWithDiagnostics($document, null, $options);
    }

    /**
     * @param array<string, mixed> $table
     * @param array<string, mixed> $options
     *
     * @return array<string>
     */
    private static function losses(array $table, array $options = []): array
    {
        return array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            self::written($table, $options)->diagnostics,
        );
    }

    /**
     * @param string $source
     * @param array<string> $losses The codes and paths in `$table`.
     * @param array<string, mixed> $table
     */
    private static function assertWritten(string $source, array $losses, array $table): void
    {
        self::assertSame($source, self::written($table)->source);
        self::assertSame(
            array_map(static fn (string $loss): string => str_replace(' ', ' /children/0', $loss), $losses),
            self::losses($table),
        );
    }
}
