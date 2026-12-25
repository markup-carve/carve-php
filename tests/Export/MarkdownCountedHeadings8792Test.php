<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The headings that count for anchors are those the export writes as headings (carve#8792).
 */
final class MarkdownCountedHeadings8792Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            [
                ":: term\n: = A\n\n::: figure\n= B\n\n![x](y)\n:::\n\n::: list-table\n- - one\n  - = C\n:::\n\n"
                    . "= A\n\n= B\n\n= C\n\n</#A> </#A-2>\n\n</#B> </#B-2>\n\n</#C> </#C-2>\n",
                "**term**\n\n# A\n\n# B\n\n![x](y)\n\n|  |  |\n| --- | --- |\n| one | C |\n\n# A\n\n"
                    . "# B\n\n# C\n\n[A](#a) [A](#a-1)\n\n[B](#b) [B](#b-1)\n\nC [C](#c)\n",
            ],
            ["::: list-table\n= H\n\n- - a\n:::\n\n= H\n\n</#H> </#H-2>\n", "# H\n\n- - a\n\n# H\n\n[H](#h) [H](#h-1)\n"],
            ["::: list-table\n- - {#a}\n    = X\n:::\n\n{#a}\n= Y\n\n</#a>\n", "|  |\n| --- |\n| X |\n\n# Y\n\nX\n"],
        ];
    }

    #[DataProvider('documents')]
    public function testOnlyWrittenHeadingsCount(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }
}
