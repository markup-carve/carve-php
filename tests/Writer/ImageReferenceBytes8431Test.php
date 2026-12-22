<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-218: an image reference keeps its source bytes where the parse replaced them in the tree (carve 8431).
 */
final class ImageReferenceBytes8431Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function provideSources(): array
    {
        return [
            'null byte with attributes' => ["![\0][]{.x}"],
            'null byte in the alt text' => ["![\0a][\0]"],
            'null byte in a later line' => ["![a\n\0][]"],
            'null byte in a quote' => ["> ![\0][]{#i}"],
            'malformed byte' => ["![\xFF][]"],
            'truncated sequence' => ["![a\xE2\x82][x]"],
            'link beside it' => ["![\0][][b\0][]"],
        ];
    }

    #[DataProvider('provideSources')]
    public function testFormatKeepsTheBytes(string $source): void
    {
        $this->assertSame($source . "\n", Carve::format($source));
    }
}
