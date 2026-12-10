<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinkBacktickRuns6713Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function spellings(): array
    {
        return [
            'two ticks before and inside the link' => ['``a[\\`\\`a]()a`', "\\`\\`a[``a]()a`\n"],
            'heading link with a bare tick behind' => ['# [\\`a]()a`', "= [\\`a]()a\\`\n"],
            'three ticks before and two inside' => ['```a[\\`\\`a]()a``', "`\\``a[\\``a]()a``\n"],
        ];
    }

    #[DataProvider('spellings')]
    public function testFormatChoosesTheFirstReadbackSpelling(string $input, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($expected, Carve::formatWithDiagnostics($expected)->source);
    }

    public function testSuppliedTreeKeepsItsBulkCandidate(): void
    {
        $blocks = [
            [
                'type' => 'paragraph',
                'children' => [
                    ['type' => 'text', 'value' => '``'],
                    ['type' => 'link', 'href' => '', 'children' => [['type' => 'text', 'value' => '``b']]],
                ],
            ],
        ];

        $result = Writer::writeBlocksWithDiagnostics($blocks);

        self::assertSame("\\``[\\``b]()\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testTrailingTickRunDoesNotTriggerLinkOpeningEscape(): void
    {
        $source = '`\``[```a]()``';
        $result = Carve::formatWithDiagnostics($source);

        self::assertSame("\\`\\``[```a]()``\n", $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($result->source, Carve::formatWithDiagnostics($result->source)->source);
    }
}
