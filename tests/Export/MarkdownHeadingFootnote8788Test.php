<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A footnote adds nothing to the anchor of its heading, and headings in notes count after those of the body, by
 * first use (carve#8788).
 */
final class MarkdownHeadingFootnote8788Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            [
                "{#a}\n= Head[^n]\n\n{#b}\n= Other^[note]\n\n[a](#a) [b](#b)\n\n[^n]: note\n",
                "# Head[^n]\n\n# Other[^1]\n\n[a](#head) [b](#other)\n\n[^1]: note\n[^n]: note\n",
            ],
            [
                "[^p]: {#a}\n  = H\n\n[^q]: {#b}\n  = H\n\n{#c}\n= H\n\nx[^q] y[^p] </#a> </#b> </#c>\n",
                "# H\n\nx[^q] y[^p] [H](#h-2) [H](#h-1) [H](#h)\n\n[^p]: # H\n[^q]: # H\n",
            ],
            ["[^n]: {#a}\n  = First\n\n{#a}\n= Second\n\n[^n] </#a>\n", "# Second\n\n[^n] [First](#first)\n\n[^n]: # First\n"],
            ["= Head[^n]\n\n</#Head>\n", "# Head\\[^n\\]\n\n[Head](#head)\n"],
            [
                "x[^n]\n\n= Head *b^[note]*\n\n</#Head-b>\n\n[^n]: y\n",
                "x[^n]\n\n# Head **b[^1]**\n\n[Head b](#head-b)\n\n[^1]: note\n[^n]: y\n",
            ],
            ["[^n]: = H\n\n= H\n\n</#H> </#H-2>\n", "# H\n\n[H](#h) </#H-2>\n\n[^n]: # H\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testTheAnchorLeavesTheFootnoteOut(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
