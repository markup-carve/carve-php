<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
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
            'a list item with a tab and CRLF' => [
                "-\t| a |\r\n\t|---|\r\n\t| 1 | 2 |\t\r\n",
                "- |= a |\n  | 1 |\n",
                [['Table row 2 has more cells than its header; dropped: 2', 18, '| 1 | 2 |']],
            ],
        ];
    }

    /**
     * @param string $input
     * @param string $source
     * @param array<array{0: string, 1: int, 2: string}> $losses
     */
    #[DataProvider('rows')]
    public function testReportsEachRow(string $input, string $source, array $losses): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
        $this->assertSame($source, $result->source);
        $this->assertSame($losses, $this->losses($input, $result->diagnostics));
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

    public function testStrictLossesMakesItAnError(): void
    {
        $result = Carve::importDocument("| a |\n|---|\n| 1 | 2 |\n", ...Opts::import(['from' => 'gfm', 'strictLosses' => true]));
        $losses = array_values(array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss));
        $this->assertSame(['error'], array_map(static fn (Diagnostic $d): string => $d->severity->value, $losses));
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
