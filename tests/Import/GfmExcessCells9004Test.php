<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-085: a GFM table row with more cells than its header reports the cells it drops. The `spec` rows are the cases
 * `ticket-carve-9004*` of the shared import fixtures.
 */
final class GfmExcessCells9004Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<array{0: string, 1: int, 2: string}>}>
     *   The input, the Carve source, and per loss its message, start offset and source text.
     */
    public static function rows(): array
    {
        $head = "| a | b |\n|---|---|\n";
        $written = "|= a |= b |\n";

        return [
            'spec code span' => [
                $head . "| 1 | `x | y` |\n",
                $written . "| 1 | `x |\n",
                [['Table row 2 has more cells than its header; dropped: y`', 20, '| 1 | `x | y` |']],
            ],
            'spec rows' => [
                $head . "| 1 | 2 | 3 | 4 |\n| 5 |\n6 | 7 | 8\n| 9 | 10 |\n",
                $written . "| 1 | 2 |\n| 5 | |\n| 6 | 7 |\n| 9 | 10 |\n",
                [
                    ['Table row 2 has more cells than its header; dropped: 3 | 4', 20, '| 1 | 2 | 3 | 4 |'],
                    ['Table row 4 has more cells than its header; dropped: 8', 44, '6 | 7 | 8'],
                ],
            ],
            'spec quote' => [
                "ü\n\n> | a |\n> |---|\n> | ü | ß |  \n",
                "ü\n\n> |= a |\n> | ü |\n",
                [['Table row 2 has more cells than its header; dropped: ß', 22, '| ü | ß |']],
            ],
            'spec empty' => [
                "| a |\n|---|\n| 1 | |\n",
                "|= a |\n| 1 |\n",
                [['Table row 2 has more cells than its header; dropped: ', 12, '| 1 | |']],
            ],
            'spec escaped' => [
                $head . "| 1 | `x \\| y` |\n| 2 |\n",
                $written . "| 1 | `x | y` |\n| 2 | |\n",
                [],
            ],
            'an escape stays as written in the dropped text' => [
                $head . "| 1 | 2 | 3 \\| 4 |  | 5\\|\n",
                $written . "| 1 | 2 |\n",
                [['Table row 2 has more cells than its header; dropped: 3 \\| 4 |  | 5\\|', 20, '| 1 | 2 | 3 \\| 4 |  | 5\\|']],
            ],
            'a form feed behind the last pipe is no cell' => [
                $head . "| 1 | 2 |\f\n| 3 | 4 | \f \n",
                $written . "| 1 | 2 |\n| 3 | 4 |\n",
                [],
            ],
            'a form feed behind the last pipe of an excess cell' => [
                $head . "| 1 | 2 | 3 |\f\n",
                $written . "| 1 | 2 |\n",
                [['Table row 2 has more cells than its header; dropped: 3', 20, "| 1 | 2 | 3 |\f"]],
            ],
            'a form feed between two pipes is a cell' => [
                $head . "| 1 | 2 |\f|\n",
                $written . "| 1 | 2 |\n",
                [["Table row 2 has more cells than its header; dropped: \f", 20, "| 1 | 2 |\f|"]],
            ],
            'a table that the closing line of a directive ends' => [
                ":::note\n| a |\n|---|\n| 1 | 2 |\n:::\n",
                null,
                [['Table row 2 has more cells than its header; dropped: 2', 20, '| 1 | 2 |']],
            ],
            'a table that the closing line of an outer directive ends' => [
                "::::note\n> | a |\n> |---|\n> | 1 | 2 |\n\n:::tip\n| a |\n|---|\n| 3 | 4 |\n::::\n",
                null,
                [
                    ['Table row 2 has more cells than its header; dropped: 2', 27, '| 1 | 2 |'],
                    ['Table row 2 has more cells than its header; dropped: 4', 57, '| 3 | 4 |'],
                ],
            ],
            'several empty cells' => [
                $head . "| 1 | 2 | | |\n",
                $written . "| 1 | 2 |\n",
                [['Table row 2 has more cells than its header; dropped:  | ', 20, '| 1 | 2 | | |']],
            ],
            'a list item with a tab and CRLF' => [
                "-\t| a |\r\n\t|---|\r\n\t| 1 | 2 |\t\r\n",
                "- |= a |\n  | 1 |\n",
                [['Table row 2 has more cells than its header; dropped: 2', 18, '| 1 | 2 |']],
            ],
        ];
    }

    /**
     * @param string $input
     * @param string|null $source
     * @param array<array{0: string, 1: int, 2: string}> $losses
     */
    #[DataProvider('rows')]
    public function testReportsEachRow(string $input, ?string $source, array $losses): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
        $this->assertSame($source ?? $result->source, $result->source);
        $this->assertSame($losses, $this->losses($input, $result->diagnostics));
    }

    /**
     * The row keeps its first cells, so the entry says that the import degraded it.
     */
    public function testTheStructuredEntryOfARow(): void
    {
        $input = "| a | b |\n|---|---|\n| 1 | `x | y` |\n";
        $found = [];
        foreach (Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->diagnostics as $diagnostic) {
            if ($diagnostic->code->value === 'import-structure-repaired') {
                $found[] = json_decode((string)json_encode($diagnostic), true);
            }
        }
        $this->assertCount(1, $found);
        $this->assertSame(
            [
                'code' => 'import-structure-repaired',
                'severity' => 'warning',
                'channel' => 'render-loss',
                'message' => 'Table row 2 has more cells than its header; dropped: y`',
                'range' => ['startOffset' => 20, 'endOffset' => 35],
                'foreignType' => 'tableRow',
                'sourceLine' => 3,
                'fidelity' => 'degraded',
                'confidence' => 'exact',
            ],
            $found[0],
        );
    }

    public function testReportsInSourceOrderWithLostFenceMeta(): void
    {
        $input = "| a |\n|---|\n| 1 | 2 |\n\n```js x=1\nb\n```\n\n| a |\n|---|\n| 1 | 3 |\n";
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
        $lines = [];
        foreach ($result->diagnostics as $diagnostic) {
            if (in_array($diagnostic->code->value, ['import-structure-repaired', 'import-attribute-dropped'], true)) {
                $lines[] = $diagnostic->sourceLine;
            }
        }
        $this->assertSame([3, 5, 11], $lines);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function linesBefore(): array
    {
        return [
            'frontmatter' => ["---\nt: 1\n---\n\n"],
            'a byte order mark' => ["\u{FEFF}"],
            'a link definition directly above' => ["[r]: /u\n"],
            'text directly above' => ["text\nmore\n"],
            'an abbreviation whose code span ends on the next line' => ["*[HTML]: a `b\nc` d\n\n"],
            'a table without a loss' => ["| x |\n|---|\n| 1 |\n\n"],
        ];
    }

    #[DataProvider('linesBefore')]
    public function testRangeCountsTheLinesBefore(string $before): void
    {
        $input = $before . "| a |\n|---|\n| 0 |\n| 1 | 2 |\n";
        $this->assertSame(
            [['Table row 3 has more cells than its header; dropped: 2', strlen($before) + 18, '| 1 | 2 |']],
            $this->losses($input, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->diagnostics),
        );
    }

    public function testAFootnoteCallWithAPipeIsReportedAsWritten(): void
    {
        $input = "| a |\n|---|\n| 1 | [^x \\| y] |\n\n[^x | y]: Note\n";
        $losses = $this->losses($input, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->diagnostics);
        $this->assertSame(
            [['Table row 2 has more cells than its header; dropped: [^x \\| y]', 12, '| 1 | [^x \\| y] |']],
            $losses,
        );
    }

    /**
     * The case `ticket-carve-9004-strict` of the shared import fixtures.
     */
    public function testStrictLossesRefuses(): void
    {
        $input = "| a | b |\n|---|---|\n| 1 | `x | y` |\n";
        $error = $this->refusal($input);
        $this->assertSame(
            [['import-structure-repaired', 'error', 'Table row 2 has more cells than its header; dropped: y`', 20, 35]],
            array_map(
                static fn (Diagnostic $d): array => [
                    $d->code->value, $d->severity->value, $d->message, $d->range?->startOffset, $d->range?->endOffset,
                ],
                $error->diagnostics,
            ),
        );
    }

    public function testStrictLossesRefusesAnEntryTheCapHides(): void
    {
        $row = "| a |\n|---|\n| 1 | 2 |\n";
        $this->assertSame([], $this->refusal($row, ['maxLosses' => 0])->diagnostics);
        // Another loss takes the only place in the record.
        $codes = array_map(
            static fn (Diagnostic $d): string => $d->code->value,
            $this->refusal("```js title\nx\n```\n\n" . $row, ['maxLosses' => 1])->diagnostics,
        );
        $this->assertSame(['import-attribute-dropped'], $codes);
    }

    public function testAnAllowedLossDoesNotRefuse(): void
    {
        $options = ['strictLosses' => true, 'allowLosses' => ['import-structure-repaired']];
        $result = Carve::importDocument("| a |\n|---|\n| 1 | 2 |\n", ...Opts::import(['from' => 'gfm'] + $options));
        $this->assertSame("|= a |\n| 1 |\n", $result->source);
        $this->assertSame([], $this->losses('', $result->diagnostics));
    }

    /**
     * The case `ticket-carve-7851-strict`: every other loss of the import stays an entry of the result.
     */
    public function testStrictLossesKeepsTheResultOfAnotherLoss(): void
    {
        foreach (["```js \"t\"\nx\n```\n", "```js \"t\"\nx\n```\n\n| a |\n|---|\n| 1 |\n"] as $input) {
            $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'strictLosses' => true]));
            $losses = array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss);
            $this->assertSame(
                [['import-attribute-dropped', 'error']],
                array_map(static fn (Diagnostic $d): array => [$d->code->value, $d->severity->value], array_values($losses)),
            );
        }
    }

    /**
     * @param string $input
     * @param array<string, mixed> $options
     */
    private function refusal(string $input, array $options = []): CarveRenderError
    {
        try {
            Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'strictLosses' => true] + $options));
        } catch (CarveRenderError $error) {
            return $error;
        }
        $this->fail('the import did not refuse');
    }

    /**
     * @param string $input
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{0: string, 1: int, 2: string}>
     */
    private function losses(string $input, array $diagnostics): array
    {
        $out = [];
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic->channel !== Channel::RenderLoss) {
                continue;
            }
            $this->assertSame('import-structure-repaired', $diagnostic->code->value);
            $this->assertSame('tableRow', $diagnostic->foreignType);
            $this->assertNotNull($diagnostic->range);
            $start = $diagnostic->range->startOffset;
            $this->assertSame(substr_count(substr($input, 0, $start), "\n") + 1, $diagnostic->sourceLine);
            $out[] = [$diagnostic->message, $start, substr($input, $start, $diagnostic->range->endOffset - $start)];
        }

        return $out;
    }
}
