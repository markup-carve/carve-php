<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleDocsStyles8233Test extends TestCase
{
    /**
     * Supply inherited-style transitions.
     *
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'normal weight inside a link' => [
                '<b id="docs-internal-guid-x">'
                . '<span style="font-weight:700">bold <a href="/x"><span style="font-weight:400">plain</span></a></span></b>',
                "{*bold *}[plain](/x)\n",
            ],
            'italic descendant without duplicate emphasis' => [
                '<b id="docs-internal-guid-x">'
                . '<span style="font-weight:700;font-style:italic">bold '
                . '<span style="font-weight:400;font-style:italic">plain</span> bold</span></b>',
                "*{/bold /}*/plain/*{/ bold/}*\n",
            ],
            'normal style breaks italic' => [
                '<b id="docs-internal-guid-x">'
                . '<span style="font-style:italic">italic <span style="font-style:normal">plain</span> italic</span></b>',
                "{/italic /}plain{/ italic/}\n",
            ],
            'normal style inside bold italic link' => [
                '<b id="docs-internal-guid-x"><span style="font-weight:700;font-style:italic">L '
                . '<a href="/x"><span style="font-style:normal">N</span></a> R</span></b>',
                "*{/L /}*{*[N](/x)*}*{/ R/}*\n",
            ],
            'bold normal style inside italic link' => [
                '<b id="docs-internal-guid-x"><span style="font-style:italic">L '
                . '<a href="/x"><span style="font-weight:700;font-style:normal">N</span></a> R</span></b>',
                "{/L /}[*N*](/x){/ R/}\n",
            ],
            'unmapped descendant style remains' => [
                '<b id="docs-internal-guid-x"><span style="font-weight:700">L '
                . '<a href="/x"><span style="font-weight:400">N '
                . '<span style="font-weight:bolder">X</span></span></a> R</span></b>',
                "{*L *}[N [X]{style=\"font-weight: bolder\"}](/x){* R*}\n",
            ],
            'mixed link under bold' => [
                '<span style="font-weight:700">A '
                . '<a href="/x"><span style="font-weight:400">plain</span> bold</a> C</span>',
                "{*A *}[plain{* bold*}](/x){* C*}\n",
            ],
            'mixed link under italic' => [
                '<span style="font-style:italic">A '
                . '<a href="/x"><span style="font-style:normal">plain</span> italic</a> C</span>',
                "{/A /}[plain{/ italic/}](/x){/ C/}\n",
            ],
            'normal weight under semantic strong' => [
                '<strong>A <span style="font-weight:normal">plain</span> C</strong>',
                "{*A *}plain{* C*}\n",
            ],
            'normal style under semantic emphasis' => [
                '<em>A <span style="font-style:normal">plain</span> C</em>',
                "{/A /}plain{/ C/}\n",
            ],
            'nested weight and style resets' => [
                '<span style="font-weight:700;font-style:italic">A <span style="font-weight:400">B '
                . '<span style="font-style:normal">C</span> D</span> E</span>',
                "*{/A /}*{/B /}C{/ D/}*{/ E/}*\n",
            ],
            'one link target around mixed runs' => [
                '<span style="font-weight:700">A <a href="/x" id="target">B '
                . '<span style="font-weight:400">N</span> C</a> D</span>',
                "{*A *}[{*B *}N{* C*}](/x){#target}{* D*}\n",
            ],
            'normal style under semantic italic' => [
                '<i>A <span style="font-style:normal">B</span> C</i>',
                "{/A /}B{/ C/}\n",
            ],
            'normal weight under semantic bold' => [
                '<b>A <span style="font-weight:normal">B</span> C</b>',
                "{*A *}B{* C*}\n",
            ],
            'reset inside nested semantic strong' => [
                '<span style="font-weight:700">A '
                . '<strong>X <span style="font-weight:400">N</span> Y</strong> C</span>',
                "{*A X *}N{* Y C*}\n",
            ],
            'normal declaration under unmapped block style' => [
                '<p style="font-weight:700">A <span style="font-weight:normal">N</span> C</p>',
                "{style=font-weight:700}\nA [N]{style=\"font-weight: normal\"} C\n",
            ],
            'normal declaration under unmapped span style' => [
                '<span style="font-style:oblique">A <span style="font-style:normal">B</span> C</span>',
                "[A [B]{style=\"font-style: normal\"} C]{style=\"font-style: oblique\"}\n",
            ],
            'semantic strong attributes stay on strong' => ['<strong id="x">A</strong>', "*A*{#x}\n"],
            'nested semantic styles retain their inherited weight' => [
                '<strong><em id="x">A</em></strong>',
                "*/A/{#x}*\n",
            ],
            'normal weight cancels attributed semantic strong' => [
                '<strong id="x"><span style="font-weight:normal">A</span></strong>',
                "[A]{#x}\n",
            ],
            'font shorthand keeps normal longhand override' => [
                '<span style="font:italic 16px Arial;font-style:normal">A</span>',
                "[A]{style=\"font: italic 16px Arial; font-style: normal\"}\n",
            ],
            'table cells keep their styled content' => [
                '<table><tr><td><span style="font-weight:700">A</span></td></tr></table>',
                "| *A* |\n",
            ],
            'semantic strong keeps a child image bold' => [
                '<strong><img src="x" alt="foo"></strong>',
                "*![foo](x)*\n",
            ],
            'styled span carries bold into a block child' => [
                '<span style="font-weight:700"><p>A</p></span>',
                "*A*\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testEffectiveStyles(string $html, string $expected): void
    {
        self::assertSame($expected, HtmlImporter::import($html, ['adapter' => 'google-docs'])->source);
    }

    public function testSocialCarriersKeepTheirDirectStrongChild(): void
    {
        foreach (
            [
                '<span class="mention"><strong>@bob</strong></span>',
                '<span class="tag"><strong>#wow</strong></span>',
            ] as $html
        ) {
            $generic = HtmlImporter::import($html, ['adapter' => 'generic'])->jsonSerialize()['tree'];
            $docs = HtmlImporter::import($html, ['adapter' => 'google-docs'])->jsonSerialize()['tree'];
            self::assertEquals($generic, $docs);
        }
    }

    public function testThousandEffectiveStyleVariants(): void
    {
        $containers = ['p', 'div', 'blockquote'];
        $weights = ['normal', '400', '500'];
        $boldWeights = ['600', '700', 'bold'];
        for ($at = 0; $at < 1000; $at++) {
            $container = $containers[$at % 3];
            $weight = $weights[$at % 3];
            $bold = $boldWeights[$at % 3];
            $sibling = $at % 2 === 0 ? '<p>Before</p>' : '';
            $inner = $at % 5 === 0
                ? '<a href="/x"><span style="font-weight:' . $weight . '">plain' . $at . '</span> link' . $at . '</a>'
                : ($at % 3 === 0
                    ? '<a href="/x"><span style="font-weight:' . $weight . '">plain' . $at . '</span></a>'
                    : '<span style="font-weight:' . $weight . ';font-style:italic">plain' . $at . '</span>');
            $html = $sibling . '<' . $container . '><b id="docs-internal-guid-' . $at . '">'
                . '<span style="font-weight:' . $bold . '">bold' . $at . ' ' . $inner . ' tail' . $at . '</span>'
                . '</b></' . $container . '>';
            $source = HtmlImporter::import($html, ['adapter' => 'google-docs'])->source;
            self::assertStringContainsString('plain' . $at, $source);
            self::assertStringContainsString('bold' . $at, $source);
            self::assertStringContainsString('tail' . $at, $source);
            self::assertStringNotContainsString('font-weight', $source);
            if ($at % 3 === 0 || $at % 5 === 0) {
                self::assertSame(1, substr_count($source, '(/x)'));
            }
        }
    }
}
