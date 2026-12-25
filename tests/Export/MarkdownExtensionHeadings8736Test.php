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
            [
                "::: list-table \"C[^n]\"\n- - x\n:::\n\n"
                    . "b[^m]\n\n[^n]: ::: details\n      {#p}\n      = X\n      :::\n\n"
                    . "[^m]: ::: details\n      {#q}\n      = X\n      :::\n\n[a](#p) [b](#q)\n",
                "|  |\n| --- |\n| x |\n\nC[^n]\n\nb[^m]\n\n[a](#x) [b](#x-1)\n\n[^n]: # X\n[^m]: # X\n",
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

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function trees(): array
    {
        return [
            'head' => [
                '{"type":"document","astVersion":"3.0","children":[{"type":"table","columns":[{"type":"table_column"}],"ch'
                    . 'ildren":[{"type":"table_head","children":[{"type":"table_row","children":[{"type":"table_cell","header":f'
                    . 'alse,"children":[{"type":"heading","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"X"}]}'
                    . ']}]}]},{"type":"table_body","children":[{"type":"table_row","children":[{"type":"table_cell","header":fal'
                    . 'se,"children":[{"type":"cell_paragraph","children":[{"type":"text","value":"b"}]}]}]}]}]},{"type":"headin'
                    . 'g","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"Y"}]},{"type":"paragraph","children":'
                    . '[{"type":"xref","key":"a","namespace":"heading"}]}]}',
                "|  |\n| --- |\n| # X |\n| b |\n\n# Y\n\nX\n",
            ],
            'foot' => [
                '{"type":"document","astVersion":"3.0","children":[{"type":"table","columns":[{"type":"table_column"}],"ch'
                    . 'ildren":[{"type":"table_body","children":[{"type":"table_row","children":[{"type":"table_cell","header":f'
                    . 'alse,"children":[{"type":"cell_paragraph","children":[{"type":"text","value":"b"}]}]}]}]},{"type":"table_'
                    . 'foot","children":[{"type":"table_row","children":[{"type":"table_cell","header":false,"children":[{"type"'
                    . ':"heading","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"X"}]}]}]}]}]},{"type":"headin'
                    . 'g","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"Y"}]},{"type":"paragraph","children":'
                    . '[{"type":"xref","key":"a","namespace":"heading"}]}]}',
                "|  |\n| --- |\n| b |\n| # X |\n\n# Y\n\nX\n",
            ],
            'list table empty fallback' => [
                '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.listTable","version":"1","required":fa'
                    . 'lse,"slots":["rows"]}],"children":[{"type":"block_extension","name":"carve.listTable","version":"1","chil'
                    . 'dren":[],"fallback":[],"slots":{"rows":[{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"t'
                    . 'ight","children":[{"type":"list_item","children":[{"type":"list","marker":{"kind":"bullet","char":"-"},"s'
                    . 'pacing":"tight","children":[{"type":"list_item","children":[{"type":"heading","level":1,"attrs":{"id":"a"'
                    . '},"children":[{"type":"text","value":"X"}]}]}]}]}]}]}},{"type":"heading","level":1,"attrs":{"id":"a"},"ch'
                    . 'ildren":[{"type":"text","value":"Y"}]},{"type":"paragraph","children":[{"type":"xref","key":"a","namespac'
                    . 'e":"heading"}]}]}',
                "|  |\n| --- |\n| X |\n\n# Y\n\n[Y](#y)\n",
            ],
            'include caption' => [
                '{"type":"document","astVersion":"3.0","children":[{"type":"include","path":"f.crv","options":{"code":true'
                    . '},"file":"f.crv","children":[{"type":"paragraph","children":[{"type":"text","value":"c"}]}],"caption":{"t'
                    . 'ype":"caption","children":[{"type":"heading","level":1,"attrs":{"id":"a"},"children":[{"type":"text","val'
                    . 'ue":"X"}]}]}},{"type":"heading","level":1,"attrs":{"id":"a"},"children":[{"type":"text","value":"Y"}]},{"'
                    . 'type":"paragraph","children":[{"type":"xref","key":"a","namespace":"heading"}]}]}',
                "c\n\n# Y\n\n[Y](#y)\n",
            ],
            'nested note' => [
                '{"type":"document","astVersion":"3.0","extensions":[{"name":"org.x.box","version":"1","required":false,"s'
                    . 'lots":[]}],"children":[{"type":"block_extension","name":"org.x.box","version":"1","children":[],"fallback'
                    . '":[{"type":"include","path":"f.crv","options":{},"file":"f.crv","children":[{"type":"footnote","key":"n",'
                    . '"namespace":"footnote","children":[{"type":"heading","level":1,"attrs":{"id":"z"},"children":[{"type":"te'
                    . 'xt","value":"Z"}]}]}]}]},{"type":"footnote","key":"n","namespace":"footnote","children":[{"type":"heading'
                    . '","level":1,"attrs":{"id":"x"},"children":[{"type":"text","value":"X"}]}]},{"type":"paragraph","children"'
                    . ':[{"type":"text","value":"q"},{"type":"footnote_ref","key":"n","namespace":"footnote"},{"type":"xref","ke'
                    . 'y":"x","namespace":"heading"}]}]}',
                "q[^n][X](#x)\n\n[^n-2]: # Z\n[^n]: # X\n",
            ],
        ];
    }

    #[DataProvider('trees')]
    public function testTheHeadingsOfASuppliedTree(string $tree, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::decodeTree($tree)));
    }

    public function testAHeadingThatTheProfileTakesOutGetsNoAnchor(): void
    {
        $tree = Carve::parse("::: details\n{#custom}\n= Hello\n:::\n\n[go](#custom)\n", Opts::of(['extensions' => ['carve.details']]));

        self::assertSame("\\# Hello\n\n[go](#custom)\n", Carve::writeTo('markdown', $tree, Opts::of(['profile' => 'comment'])));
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
