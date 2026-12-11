<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MultilineImageReferenceProbeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'replay 0352' => ["![a][r\nx]\n^ cap\n", "![a][r\nx]\n\\^ cap\n"],
            'another label' => ["![alt][note\nname]\n^ caption\n", "![alt][note\nname]\n\\^ caption\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testMultilineImageReferenceTailFormatsWithoutProbeException(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::format($source));
    }
}
