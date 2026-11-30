<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports of carve-php 0.1.18 Djot importer tests (tests/TestCase/Converter/*).
final class DjotImportPortsBatch3Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function braceRuns(): array
    {
        return [
            'unindented continuation' => ["{#one\nkey=1}\nalpha\n", "{\\#one\nkey=1}\nalpha\n", "<p>{#one\nkey=1}\nalpha</p>"],
            'quoted' => ["> {#one\n> key=1}\n> alpha\n", "> {\\#one\n> key=1}\n> alpha\n", "<blockquote><p>{#one\nkey=1}\nalpha</p></blockquote>"],
            'indented continuation is a run' => ["{#one\n key=1}\nalpha\n", "{#one key=1}\nalpha\n", '<p id="one" key="1">alpha</p>'],
        ];
    }

    // ARefusedDjotBraceRunEscapesItsOpenerTest::testTheOpenerStaysText
    #[DataProvider('braceRuns')]
    public function testARefusedBraceRunStaysText(string $djot, string $carve, string $html): void
    {
        $source = Carve::importDocument($djot, ['from' => 'djot'])->source;
        $this->assertSame($carve, $source);
        $this->assertSame($html, Carve::render($source));
    }
}
