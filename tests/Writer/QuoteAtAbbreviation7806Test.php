<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-105, C2-W-117: a quote sees the letters of an abbreviation beside it, so its kind is lost only where it reads back
 * as another one.
 */
final class QuoteAtAbbreviation7806Test extends TestCase
{
    #[DataProvider('quotes')]
    public function testAQuoteBesideAnAbbreviationKeepsItsKind(string $line): void
    {
        $source = $line . "\n\n*[HTML]: H\n";
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    public function testAnotherKindIsStillReported(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("HTML'b\n\n*[HTML]: H\n")), true);
        $tree['children'][0]['children'][1]['kind'] = 'left_single_quote';
        $tree['children'][0]['children'][1]['glyph'] = "\u{2018}";
        $document = Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR));

        self::assertSame(
            ['/children/0/children/1/kind', '/children/0/children/1/glyph'],
            array_map(static fn ($entry): ?string => $entry->path, Carve::writeWithDiagnostics($document)->diagnostics),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function quotes(): array
    {
        return [
            'behind an abbreviation' => ["x HTML'\u{E9}"],
            'in front of an abbreviation' => ["bb'HTML"],
            'between two' => ["HTML'HTML"],
            'beside a mark' => ["HTML'*b*"],
        ];
    }
}
