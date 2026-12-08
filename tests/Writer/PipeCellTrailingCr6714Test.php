<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PipeCellTrailingCr6714Test extends TestCase
{
    public function testTicketCellEndsWithCrInsideItsRow(): void
    {
        $source = "|b\r|\n";
        $parsed = Carve::parseWithLayout($source);
        $result = Carve::writeWithDiagnostics($parsed->tree, null, $parsed->layout);

        self::assertSame("| b\r |\n", $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($result->source, Carve::format($source));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function cellSources(): array
    {
        return [
            'empty cell' => ["|\r|\n"],
            'second column' => ["| a |b\r|\n"],
            'header' => ["|= b\r |\n"],
            'quote' => ["> | b\r |\n"],
            'middle of cell' => ["| b\rc |\n"],
            'emphasis' => ["| /b\r/ |\n"],
            'strong' => ["| *b\r* |\n"],
        ];
    }

    #[DataProvider('cellSources')]
    public function testCrRemainsInsideTheCellLine(string $source): void
    {
        $result = Carve::writeWithDiagnostics(Carve::parse($source));

        self::assertSame([], $result->diagnostics);
        self::assertSame($result->source, Carve::format($source));
    }
}
