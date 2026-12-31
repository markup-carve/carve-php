<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DerivedTextBudgetExportTest extends TestCase
{
    public function testAnOversizedExpansionLeavesBudgetForLaterOccurrences(): void
    {
        $cases = ClauseCaseFiles::read();

        foreach ($cases as $case) {
            $id = $case['id'];
            if ($id !== 'CC-590' && $id !== 'CC-1475') {
                continue;
            }
            $tree = $case['tree'] ?? Carve::parse($case['input']);
            $suffixes = $id === 'CC-590'
                ? ['markdown' => 'Z<abbr title="c">Y</abbr>X' . "\n", 'text' => 'ZY (c)X' . "\n"]
                : ['markdown' => ' B <abbr title="zzzzzzzzzz">C</abbr>' . "\n", 'text' => ' B C (zzzzzzzzzz)' . "\n"];

            $exporters = ['markdown' => new MarkdownExporter(), 'plain' => new PlainTextExporter(), 'ansi' => new AnsiExporter()];
            foreach ($exporters as $target => $exporter) {
                $result = $exporter->export(Opts::document($tree));
                $output = $target === 'ansi' ? (string)preg_replace('/\e\[[0-9;]*m/', '', $result->output) : $result->output;
                $suffix = $suffixes[$target === 'markdown' ? 'markdown' : 'text'];
                self::assertSame($suffix, substr($output, -strlen($suffix)), $id . ' ' . $target);
                // C2-T-084: Markdown also reports each definition whose uses all stand past the budget.
                $dropped = $target === 'markdown' ? array_fill(0, $id === 'CC-590' ? 2 : 1, 'markdown-abbreviation-dropped') : [];
                self::assertSame([...$dropped, 'derived-text-budget'], $result->codes(), $id . ' ' . $target);
            }
        }
    }
}
