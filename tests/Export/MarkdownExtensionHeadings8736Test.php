<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The headings and notes in the blocks of an extension, in the Markdown export (carve#8736).
 */
final class MarkdownExtensionHeadings8736Test extends TestCase
{
    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            [
                "::: list-table\n- - {#a}\n    = X\n:::\n\n:: t\n: {#a}\n  = Y\n\n</#a>\n",
                "|  |\n| --- |\n| X |\n\n**t**\n\n# Y\n\nX\n",
            ],
            [
                "::: list-table\n- - = H\n:::\n\n= H\n\n= H\n\n</#H> </#H-2> </#H-3>\n",
                "|  |\n| --- |\n| H |\n\n# H\n\n# H\n\nH [H](#h) [H](#h-1)\n",
            ],
            [
                "> ::: list-table\n> - - ::: list-table\n>     - - {#a}\n>         = X\n>     :::\n> :::\n\n{#a}\n= Y\n\n</#a>\n",
                "> |  |\n> | --- |\n> | \\|  \\| \\| --- \\| \\| X \\| |\n\n# Y\n\nX\n",
            ],
            [
                "::: details\n{#a}\n= X\n:::\n\n{#a}\n= Y\n\n</#a>\n",
                "# X\n\n# Y\n\n[X](#x)\n",
            ],
            [
                "::: spoiler\n= H\n:::\n\n= H\n\n</#H> </#H-2>\n",
                "# H\n\n# H\n\n[H](#h) [H](#h-1)\n",
            ],
            [
                "x[^n]\n\n= H\n\n[^n]: ::: details\n      = H\n      :::\n\n</#H> </#H-2>\n",
                "x[^n]\n\n# H\n\n[H](#h) [H](#h-1)\n\n[^n]: # H\n",
            ],
            [
                "::: list-table \"C^[cap]\"\n- - q^[one]\n:::\n",
                "|  |\n| --- |\n| q[^1] |\n\nC[^2]\n\n[^1]: one\n[^2]: cap\n",
            ],
            [
                "::: details \"More\"\n= H\n:::\n\n= H-1\n\n{#z}\n= H\n\n[go](#z)\n",
                "**More**\n\n# H\n\n# H-1\n\n# H\n\n[go](#h-2)\n",
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testTheWrittenBlocksCount(string $source, string $expected): void
    {
        $options = Opts::of(['extensions' => ['carve.listTable', 'carve.details', 'carve.spoilerBlock']]);
        $tree = Carve::parse($source, $options);

        self::assertStringContainsString('"block_extension"', Carve::encodeTree($tree));
        self::assertSame($expected, Carve::writeTo('markdown', $tree));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lines(): array
    {
        $heading = '{"type":"heading","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"X"}]}';

        return [
            'cell' => [
                '{"type":"table","columns":[{"type":"table_column"}],"children":[{"type":"table_body","children":['
                    . '{"type":"table_row","children":[{"type":"table_cell","header":false,"children":[' . $heading . ']}]}]}]}',
                "|  |\n| --- |\n| # X |\n\n# Y\n\nX\n",
            ],
            'caption' => [
                '{"type":"block_quote","children":[{"type":"paragraph","children":[{"type":"text","value":"q"}]}],'
                    . '"caption":{"type":"caption","children":[' . $heading . ']}}',
                "> q\n\n\\# X\n\n# Y\n\nX\n",
            ],
        ];
    }

    #[DataProvider('lines')]
    public function testAHeadingOnOneLineGetsNoAnchor(string $block, string $expected): void
    {
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","stages":["referenceResolution"],"children":[' . $block
            . ',{"type":"heading","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"Y"}]}'
            . ',{"type":"paragraph","children":[{"type":"xref","key":"a","namespace":"heading","href":"#a"}]}]}',
        );

        self::assertSame($expected, Carve::writeTo('markdown', $tree));
    }
}
