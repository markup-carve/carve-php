<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class MetadataGroupPositionTest extends TestCase
{
    public function testRepairKeepsLaterYamlTyped(): void
    {
        $metadata = "---yaml\nk: v\n---\n";
        $source = "**x**\n\n" . $metadata;
        $expected = "\\*\\*x**\n\n" . $metadata;
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($expected, Carve::format($expected));
        self::assertSame($expected, Carve::write(Carve::parse($source)));
    }

    public function testRepairDistinguishesTheFirstOfTwoYamlGroups(): void
    {
        $source = "---yaml\na: b\n---\n\n**x**\n\n---yaml\nk: v\n---\n";
        self::assertSame("---\na: b\n---\n\n\\*\\*x**\n\n---yaml\nk: v\n---\n", Carve::format($source));
    }
}
