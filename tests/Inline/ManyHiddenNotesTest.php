<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-089: a note reads the same behind any number of notes that a code span leaves open (carve#8711).
 */
final class ManyHiddenNotesTest extends TestCase
{
    /**
     * @return array<int, array{int}>
     */
    public static function noteCounts(): array
    {
        return [7 => [7], 8 => [8], 40 => [40], 198 => [198]];
    }

    public function testManyNotesBehindOneCodeSpanStayLinear(): void
    {
        $render = static function (int $count): float {
            $source = '^[[^`]]` ' . str_repeat('^[x] ', $count) . "`\n";
            $best = INF;
            for ($round = 0; $round < 3; $round++) {
                $start = hrtime(true);
                Carve::parse($source);
                $best = min($best, hrtime(true) - $start);
            }

            return $best;
        };

        // Four times the notes: 4 when linear, 16 when each note copies the list of the ones in front.
        $this->assertLessThan(8, $render(32000) / $render(8000));
    }

    #[DataProvider('noteCounts')]
    public function testANoteBehindNotesThatACodeSpanLeavesOpen(int $count): void
    {
        $html = Carve::render(str_repeat("^[[^`]]`\n", $count) . "^[a ^[b]]`\n");

        $this->assertStringStartsWith('<p>' . str_repeat("^[[^<code>]]</code>\n", $count) . '<a id="fnref1"', $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
        $this->assertStringContainsString('<p>a ^[b]<a href="#fnref1"', $html);
    }
}
