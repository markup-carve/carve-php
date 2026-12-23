<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-002: a reader drops the blanks that start a line, so a block marker behind them still needs its escape.
 */
final class BlankBeforeMarker7675Test extends TestCase
{
    /**
     * @return array<int, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            [' z. a', ' z\. a'],
            ["  z. a\tb", "  z\\. a\tb"],
            [' - a', ' \- a'],
            [' # a', ' \# a'],
            [' > a', ' \> a'],
            ["\t1. a", "\t1\\. a"],
        ];
    }

    #[DataProvider('texts')]
    public function testAMarkerBehindBlanksIsEscaped(string $text, string $source): void
    {
        $result = Carve::writeWithDiagnostics(new Document([new Paragraph([new Text($text)])]));

        self::assertSame($source . "\n", $result->source);
        self::assertSame(['/children/0/children/0/value'], array_column($result->diagnostics, 'path'));
        $read = Carve::parse($result->source);
        self::assertCount(1, $read->children);
        self::assertInstanceOf(Paragraph::class, $read->children[0]);
    }
}
