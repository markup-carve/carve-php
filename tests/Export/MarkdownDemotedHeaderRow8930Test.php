<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `table-header-row-demoted` is reported only for a row that has a header cell (carve#8930).
 */
final class MarkdownDemotedHeaderRow8930Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function tables(): array
    {
        return [
            'row span' => ["| a |\n| ^ |\n", "|  |\n| --- |\n| a |\n|  |\n", ['table-span-flattened']],
            'two span rows' => ["| a |\n| ^ |\n| ^ |\n", "|  |\n| --- |\n| a |\n|  |\n|  |\n", ['table-span-flattened']],
            'marked span' => ["| a |\n|= ^ |\n", "|  |\n| --- |\n| a |\n|  |\n", ['table-span-flattened']],
            'header row' => ["| a |\n|= b |\n", "|  |\n| --- |\n| a |\n| b |\n", ['table-header-row-demoted']],
            'header row with a span' => [
                "| a | b |\n|= c | < |\n",
                "|  |  |\n| --- | --- |\n| a | b |\n| c |  |\n",
                ['table-header-row-demoted', 'table-span-flattened'],
            ],
            'span mark in the head' => [
                "|= a |\n|= ^ |\n| b |\n",
                "| a |\n| --- |\n|  |\n| b |\n",
                ['table-span-flattened', 'table-header-row-demoted'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $output
     * @param array<string> $codes
     */
    #[DataProvider('tables')]
    public function testReportsOnlyRowsWithAHeaderCell(string $source, string $output, array $codes): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse($source));

        self::assertSame($output, $result->output);
        self::assertSame($codes, $result->codes());
        foreach ($result->diagnostics as $diagnostic) {
            self::assertSame(Severity::Warning, $diagnostic->severity);
        }
    }

    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function listTables(): array
    {
        $span = 'table-span-flattened';
        $demoted = 'table-header-row-demoted';

        return [
            'span mark in the head' => [
                "{header-rows=2}\n::: list-table\n- - a\n- - ^\n- - b\n:::\n",
                "|= a |\n|= ^ |\n| b |\n",
                [$demoted, $span],
            ],
            'head without a body' => [
                "{header-rows=2}\n::: list-table\n- - a\n- - ^\n:::\n",
                "|= a |\n|= ^ |\n",
                [$demoted, $span],
            ],
            'two header rows' => [
                "{header-rows=2}\n::: list-table\n- - a\n- - b\n- - c\n:::\n",
                "|= a |\n|= b |\n| c |\n",
                [$demoted],
            ],
            'span mark in the body' => [
                "{header-rows=1}\n::: list-table\n- - a\n- - b\n- - ^\n:::\n",
                "|= a |\n| b |\n| ^ |\n",
                [$span],
            ],
            'no header row' => [
                "::: list-table\n- - a\n- - ^\n:::\n",
                "| a |\n| ^ |\n",
                [$span],
            ],
        ];
    }

    /**
     * @param string $list
     * @param string $native
     * @param array<string> $codes
     */
    #[DataProvider('listTables')]
    public function testAListTableReportsWhatItsNativeTableReports(string $list, string $native, array $codes): void
    {
        $exporter = new MarkdownExporter();
        $table = $exporter->export(Carve::parse($native));
        $trees = [
            'div' => Carve::parse($list),
            'extension' => Carve::parse($list, Opts::of(['extensions' => [ListTable::bundle()]])),
        ];
        foreach ($trees as $kind => $tree) {
            $result = $exporter->export($tree);
            self::assertSame($table->output, $result->output, $kind);
            // A native span is reported at the cell that covers it, a list-table span at its mark, so the order differs.
            self::assertEqualsCanonicalizing($codes, $result->codes(), $kind);
        }
        self::assertEqualsCanonicalizing($codes, $table->codes());
    }

    public function testStrictLossesAcceptsTheAllowedSpan(): void
    {
        $in = fopen('php://memory', 'w+b');
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "| a |\n| ^ |\n");
        rewind($in);
        $args = ['render', '--to', 'markdown', '--strict-losses', '--allow-loss', 'table-span-flattened', '-'];
        $status = Command::main($args, $in, $out, $err);

        self::assertSame(0, $status);
        self::assertSame('', stream_get_contents($err, -1, 0));
        self::assertSame("|  |\n| --- |\n| a |\n|  |\n", stream_get_contents($out, -1, 0));
    }
}
