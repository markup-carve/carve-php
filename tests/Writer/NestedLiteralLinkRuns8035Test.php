<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\TestCase;

/**
 * carve#8035: the Stage B write of a paragraph with many literal brackets freed one `]` per kind rescue round, then 100
 * `[` per round at the C2-I-118 cap (fuzz smoke nest 26).
 */
final class NestedLiteralLinkRuns8035Test extends TestCase
{
    public function testSuppliedTreeReadsBackUnchanged(): void
    {
        $source = str_repeat('[', 100) . str_repeat('\\[', 150) . 'a' . str_repeat('\\](u)', 150) . str_repeat('](u)', 100) . "\n";

        WrittenAs::assert($source, Carve::write(Carve::parse($source)));
    }

    public function testDjotImportEscapesEveryLiteralBracket(): void
    {
        $result = Carve::importDocument(self::djot(400), ...Opts::import(['from' => 'djot']));

        WrittenAs::assert(
            str_repeat('\\[', 400) . 'a' . str_repeat('](u)', 400) . "\n",
            $result->source,
        );
    }

    public function testDjotLinksPastTheTreeLimitAreRefused(): void
    {
        $this->expectException(ImportInputError::class);

        Carve::importDocument(str_repeat('[', 400) . 'a' . str_repeat('](u)', 400) . "\n", ...Opts::import(['from' => 'djot']));
    }

    public function testDjotImportIsLinear(): void
    {
        $excess = Linearity::excess(
            static fn () => Carve::importDocument(self::djot(500), ...Opts::import(['from' => 'djot'])),
            static fn () => Carve::importDocument(self::djot(2000), ...Opts::import(['from' => 'djot'])),
            4,
            1,
        );

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    private static function djot(int $n): string
    {
        return str_repeat('\\[', $n) . 'a' . str_repeat('\\](u)', $n) . "\n";
    }
}
