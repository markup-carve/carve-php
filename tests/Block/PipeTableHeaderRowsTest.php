<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#6663, carve#6664: `header-rows` sets the head of a pipe table (C2-B-186), and an empty `body-rows` with a
 * footer count of all the rows leaves no head (C2-B-187). The render cases CC-2237 to CC-2240, CC-2246 and CC-2248
 * are held on carve#6837 for their final line feed; these check the same markup without it.
 */
final class PipeTableHeaderRowsTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        $out = [];
        $all = ClauseCaseFiles::read();
        foreach ($all as $case) {
            if (in_array($case['id'], ['CC-2237', 'CC-2238', 'CC-2239', 'CC-2240', 'CC-2246', 'CC-2248'], true)) {
                $out[$case['id']] = [$case['id'], $case['input'], $case['expected']['html']];
            }
        }

        return $out;
    }

    #[DataProvider('cases')]
    public function testRendersTheHeadTheCountSets(string $id, string $source, string $html): void
    {
        self::assertSame(rtrim($html, "\n"), Carve::renderWithDiagnostics($source)->html, $id);
    }

    public function testACountAboveTheRowsTakesThemAll(): void
    {
        self::assertSame(
            "<table>\n  <thead>\n    <tr><td>a</td></tr>\n    <tr><td>b</td></tr>\n  </thead>\n</table>",
            Carve::renderWithDiagnostics("{header-rows=3}\n| a |\n| b |\n")->html,
        );
    }

    /**
     * C2-B-174, C2-B-185: a cell that a continuation line forms in a head row is a cell of the head, so a mark spans it.
     */
    public function testAMarkSpansAFormedHeadCell(): void
    {
        $html = Carve::render("|= A |= B |\n|= ^ |= C |\n+ | | D |\n|= x |= y | ^ |\n| 1 | 2 | 3 |\n");

        self::assertStringContainsString(
            '<tr><th scope="col">C</th><td rowspan="2">D</td></tr>' . "\n"
            . '    <tr><th scope="col">x</th><th scope="col">y</th></tr>' . "\n  </thead>",
            $html,
        );
    }

    /**
     * C2-B-176: a formed data cell ends the head above its row.
     */
    public function testAFormedDataCellEndsTheHead(): void
    {
        $html = Carve::render("|= A |\n|= B |\n+ | D |\n| ^ |= C |\n+ | | E |\n");

        self::assertLessThan(strpos($html, 'C'), strpos($html, '<tbody>'));
    }
}
