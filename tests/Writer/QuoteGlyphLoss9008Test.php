<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a quote that reads back with another kind loses its glyph with it, and each of the two fields is reported.
 */
final class QuoteGlyphLoss9008Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}> The source and the lost fields.
     */
    public static function sources(): iterable
    {
        $fields = static fn (int $quote): array => array_map(
            static fn (string $path): string => '/children/0/children/' . $path,
            [$quote . '/kind', $quote . '/glyph', ($quote + 1) . '/value'],
        );

        yield 'the text of the fuzz run' => [
            "[\"b=\"](/u) \"c:\"{%n%} \"d=\"\\ e:\"[f](/v)\" \"g:\"\\\r\"h=\"\r",
            $fields(22),
        ];

        yield 'double quotes alone' => ["\"g:\"\\\r\"h=\"\r", $fields(6)];
        yield 'single quotes' => ["x 'a\\\r'h='\r", $fields(5)];
    }

    /**
     * @param string $source
     * @param list<string> $paths
     */
    #[DataProvider('sources')]
    public function testBothFieldsAreReported(string $source, array $paths): void
    {
        $this->assertSame($paths, self::paths(Carve::formatWithDiagnostics($source)->diagnostics));
    }

    /**
     * An apostrophe has the glyph of a right single quote, so only the kind is lost (C2-A-098).
     */
    public function testAnEqualGlyphIsNoLoss(): void
    {
        $this->assertSame(['/children/0/children/1/kind'], self::lostBetween('a', [
            ['kind' => 'right_single_quote', 'glyph' => '’', 'source' => "'"],
        ], 'b'));
    }

    /**
     * The left quote reads back as a right one, and so does the apostrophe behind it: its glyph stays.
     */
    public function testAQuoteBehindAChangedQuoteKeepsItsGlyph(): void
    {
        $path = '/children/0/children/';
        $this->assertSame([$path . '1/kind', $path . '1/glyph', $path . '2/kind'], self::lostBetween('x', [
            ['kind' => 'left_double_quote', 'glyph' => '“', 'source' => '"'],
            ['kind' => 'apostrophe', 'glyph' => '’', 'source' => "'"],
        ], 'x'));
    }

    /**
     * C2-A-188: where a sign came from is no content, so it is no lost field.
     */
    public function testTheSourceSegmentsOfADashAreNoLoss(): void
    {
        $segments = [['startLine' => 1, 'startColumn' => 2, 'endLine' => 1, 'endColumn' => 4, 'startOffset' => 1, 'endOffset' => 3]];
        $paths = self::lostBetween('x', [
            ['kind' => 'en_dash', 'glyph' => '–', 'source' => '--', 'segments' => $segments],
            ['kind' => 'em_dash', 'glyph' => '—', 'source' => '---'],
        ], 'x');

        $this->assertNotSame([], $paths);
        $this->assertSame([], preg_grep('/segments/', $paths));
    }

    /**
     * @param string $before
     * @param list<array<string, mixed>> $signs
     * @param string $after
     *
     * @return list<string|null>
     */
    private static function lostBetween(string $before, array $signs, string $after): array
    {
        $signs = array_map(static fn (array $sign): array => ['type' => 'smart_punctuation'] + $sign, $signs);
        $tree = Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => $before], ...$signs, ['type' => 'text', 'value' => $after]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        return self::paths(Carve::writeWithDiagnostics($tree)->diagnostics);
    }

    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string|null>
     */
    private static function paths(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $entry): ?string => $entry->path, $diagnostics);
    }
}
