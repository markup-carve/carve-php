<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The number of a repeated heading skips an anchor that another heading has (carve#8794).
 */
final class MarkdownTakenAnchor8794Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            ["= H\n\n= H-1\n\n{#z}\n= H\n\n</#z>\n", "# H\n\n# H-1\n\n# H\n\n[H](#h-2)\n"],
            ["= H\n\n= H\n\n{#z}\n= H-1\n\n</#z>\n", "# H\n\n# H\n\n# H-1\n\n[H-1](#h-1-1)\n"],
            [
                "= H\n\n= H-1\n\n= H-2\n\n{#y}\n= H\n\n{#z}\n= H\n\n</#y> </#z>\n",
                "# H\n\n# H-1\n\n# H-2\n\n# H\n\n# H\n\n[H](#h-3) [H](#h-4)\n",
            ],
            ["[^n]: {#z}\n  = H\n\n= H\n\n= H-1\n\nx[^n] </#z>\n", "# H\n\n# H-1\n\nx[^n] [H](#h-2)\n\n[^n]: # H\n"],
            ["= !\n\n= -1\n\n{#z}\n= ?\n\n</#z>\n", "# !\n\n# -1\n\n# ?\n\n[?](#-2)\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testTakenAnchorIsSkipped(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
