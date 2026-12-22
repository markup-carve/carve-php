<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Resolve;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-075, C2-B-184: resolution reads the content of a cell that a continuation row joined.
 */
final class JoinedCellResolutionTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function references(): array
    {
        return [
            'a shortcut in the continuation' => ["||\n+[x]|\n[x]: u"],
            'the other forms in the row' => ["|a [v] [w][] [t][x] ![y]|\n+b|\n\n[v]: u\n\n[w]: u\n\n[x]: u\n\n[y]: u\n"],
            'a reference in a cell without a fragment' => ["|a|[x]|\n+b|\n\n[x]: u\n"],
        ];
    }

    #[DataProvider('references')]
    public function testAReferenceInAJoinedRowUsesItsDefinition(string $source): void
    {
        self::assertSame([], Carve::lint($source));
        self::assertSame([], Carve::parseWithDiagnostics($source)->diagnostics);
        self::assertStringContainsString('"u"', Carve::render($source));
    }

    public function testFootnotesAreNumberedCellByCell(): void
    {
        $html = Carve::render("|a|b[^y]|\n+[^x]|c^[z]|\n\n[^x]: u\n\n[^y]: v\n");

        preg_match_all('/<sup>(\d)<\/sup>|<p>(\w)</', $html, $marks, PREG_SET_ORDER);
        self::assertSame(['1', '2', '3', 'u', 'v', 'z'], array_map(static fn (array $mark): string => end($mark), $marks));
    }
}
