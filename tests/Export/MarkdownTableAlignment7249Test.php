<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7249: the header mark wins over `aligns` in the GFM separator row (C2-B-213).
 */
final class MarkdownTableAlignment7249Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'right over left' => ["{aligns=left}\n|={>} A |\n| a |\n", "| A |\n| ---: |\n| a |\n"],
            'left over right' => ["{aligns=right}\n|={<} A |\n| a |\n", "| A |\n| :--- |\n| a |\n"],
            'center over right' => ["{aligns=right}\n|={~} A |\n| a |\n", "| A |\n| :---: |\n| a |\n"],
            'second column' => ["{aligns=left,left}\n|= B |={>} A |\n| b | a |\n", "| B | A |\n| :--- | ---: |\n| b | a |\n"],
            'matching control' => ["{aligns=right}\n|={>} A |\n| a |\n", "| A |\n| ---: |\n| a |\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testResolvedColumnAlignment(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
