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
        $quote = ['type' => 'smart_punctuation', 'kind' => 'right_single_quote', 'glyph' => '’', 'source' => "'"];
        $children = [['type' => 'text', 'value' => 'a'], $quote, ['type' => 'text', 'value' => 'b']];
        $tree = Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $children]],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(['/children/0/children/1/kind'], self::paths(Carve::writeWithDiagnostics($tree)->diagnostics));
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
