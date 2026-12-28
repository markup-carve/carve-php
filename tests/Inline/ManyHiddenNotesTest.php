<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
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
        $small = self::notes(2000);
        $large = self::notes(32000);
        $excess = Linearity::excess(static fn () => Carve::parse($small), static fn () => Carve::parse($large), 16, 1, 3, 2.0);

        // About 3.4 when each note copies the list of the ones in front, and 0.9 without.
        $this->assertLessThanOrEqual(2.0, $excess);
    }

    public function testAQuadraticParseFails(): void
    {
        $parse = static fn (int $count): Document => Carve::parse(self::notes($count));

        $this->assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($parse, 500));
    }

    private static function notes(int $count): string
    {
        return '^[[^`]]` ' . str_repeat('^[x] ', $count) . "`\n";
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
