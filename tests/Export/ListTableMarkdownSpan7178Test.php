<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\CarveExportError;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js test/export-markdown-list-table-span-7178.test.ts (carve#7178).
 */
final class ListTableMarkdownSpan7178Test extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "::: list-table\n- - a\n  - b\n- - ^\n  - <\n:::\n";

    public function testReportsEachFlattenedMarkAtItsListItem(): void
    {
        $tree = Carve::parse(self::SOURCE, Opts::of(['extensions' => [ListTable::bundle()]]));
        $result = (new MarkdownExporter())->export($tree);

        self::assertSame("|  |  |\n| --- | --- |\n| a | b |\n|  |  |\n", $result->output);
        self::assertSame(
            ['table-header-row-demoted', 'table-span-flattened', 'table-span-flattened'],
            $result->codes(),
        );
        self::assertSame(
            [
                '/children/0/slots/rows/0/children/1/children/0/children/0',
                '/children/0/slots/rows/0/children/1/children/0/children/1',
            ],
            array_map(static fn ($diagnostic): ?string => $diagnostic->path, array_slice($result->diagnostics, 1)),
        );
    }

    public function testStrictLossesCountsSuppressedSpanMarks(): void
    {
        $tree = Carve::parse(self::SOURCE, Opts::of(['extensions' => [ListTable::bundle()]]));
        try {
            (new MarkdownExporter())->export($tree, Opts::of(['strictLosses' => true, 'maxLosses' => 1]));
            self::fail('strictLosses accepted flattened span marks');
        } catch (CarveExportError $error) {
            self::assertSame(['table-header-row-demoted'], array_map(static fn ($d): string => $d->code->value, $error->diagnostics));
            self::assertSame(2, $error->suppressedDiagnostics);
        }
    }

    public function testNativeSpanAnchorStillHasOneLoss(): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse("| a | < |\n"));
        self::assertSame(['table-span-flattened'], $result->codes());
        self::assertSame('/children/0/children/0/children/0/children/0', $result->diagnostics[0]->path);
    }
}
