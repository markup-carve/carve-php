<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use League\CommonMark\CommonMarkConverter;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Markdown export of delimiter runs that touch or nest, ported from carve-js main (#5883, #5841).
 */
final class MarkdownInlineRunsPortTest extends TestCase
{
    /**
     * @return array<array{string, string}>
     */
    public static function hardBreakRows(): array
    {
        // carve-js 0.1.17 markdown-wrapper-hard-breaks, markdown-terminal-hard-break and the definition-term row of
        // padded-emphasis-behind-an-escape-and-at-the-wrapper-lines (carve#7050).
        return [
            [":: word\\\\\n: definition\n", "**word\\\\**\n\ndefinition\n"],
            [":: word \\\n: definition\n", "**word <br>**\n\ndefinition\n"],
            [":: word\\\n: definition\n", "**word<br>**\n\ndefinition\n"],
            [":: word\t\\\n: definition\n", "**word\t<br>**\n\ndefinition\n"],
            [":: word  \\\n: definition\n", "**word  <br>**\n\ndefinition\n"],
            ["{*a \\\n*}\n", "**a <br>**\n"],
            ["{/a \\\n/}\n", "*a <br>*\n"],
            ["{~a \\\n~}\n", "~~a <br>~~\n"],
            ["x {*a\\\n*} y\n", "x **a<br>** y\n"],
            ["x {/a\\\n/} y\n", "x *a<br>* y\n"],
            ["x {~a\\\n~} y\n", "x ~~a<br>~~ y\n"],
            ["::: figure\n![a](x.png)\n^ p\\\n:::\n^ g\\\n", "![a](x.png)\n\n*p<br>*\n\n**g<br>**\n"],
            ["::: figure\n![a](x.png)\n^ p \\\n:::\n^ g \\\n", "![a](x.png)\n\n*p <br>*\n\n**g <br>**\n"],
            ["{*\na\\\n*}\n", "**a<br>**\n"],
            ["{/\na\\\n/}\n", "*a<br>*\n"],
            ["{~\na\\\n~}\n", "~~a<br>~~\n"],
            ["{*\n{/a/}\\\n*}\n", "**<em>a</em><br>**\n"],
            [":: \\ t\\ \n: d", "\u{00A0}**t<br>**\n\nd\n"],
            ["a\\\n", "a<br>\n"],
            ["\\\n", "<br><!---->\n"],
            ["a\\\nb\n", "a\\\nb\n"],
            ["a\\\n\\\n", "a\\\n<br>\n"],
        ];
    }

    #[DataProvider('hardBreakRows')]
    public function testHardBreakAtTheEndOfInlineContentIsBr(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testStoredTreesKeepTheirTerminalHardBreak(): void
    {
        // carve-js 0.1.17 test/markdown-terminal-hard-break.test.ts, its 1.x tree fixtures (carve#7050).
        $path = __DIR__ . '/../fixtures/markdown-terminal-hard-break-7050.json';
        /** @var array<array{template: string, name: string, document: array<string, mixed>, markdown: string}> $rows */
        $rows = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(68, $rows);
        foreach ($rows as $row) {
            $tree = Carve::migrateTree((string)json_encode($row['document']))->tree;
            self::assertSame($row['markdown'], Carve::writeTo('markdown', $tree), $row['template'] . '/' . $row['name']);
        }
    }

    /**
     * @return array<array{string, string}>
     */
    public static function adjacentRunRows(): array
    {
        // carve-js 0.1.17 test/adjacent-markdown-runs-merge.test.ts (carve-js#5822, carve#2045).
        return [
            ["{~~x~}\n", "~~\\~x~~\n"],
            ["{~x~~}\n", "~~x\\~~~\n"],
            ["a {~~x~}b\n", "a ~~\\~x~~b\n"],
            ['{~~x~}', "~~\\~x~~\n"],
            ["~~{~x~}\n", "\\~\\~~~x~~\n"],
            ["a~{~x~}\n", "a\\~~~x~~\n"],
            ["{~x~}~b\n", "~~x~~\\~b\n"],
            ["a {/x/}{/y/}\n", "a *x*<em>y</em>\n"],
            ["a {*x*}{*y*}\n", "a **x**<strong>y</strong>\n"],
            ["{/x/}{/y/}{/z/}\n", "*x*<em>y</em>*z*\n"],
            ["a {*x*}{/y/}\n", "a **x***y*\n"],
            ["a {/x/}{*y*}\n", "a *x***y**\n"],
            ["{/{*x*}/}{/{*y*}/}\n", "***x***<em>**y**</em>\n"],
            ["a {/{*x*}/}{/y/}\n", "a ***x***<em>y</em>\n"],
            ["a {~x~}{~y~}\n", "a ~~x~~<del>y</del>\n"],
            ["{~x~}{~y~}{~z~}\n", "~~x~~<del>y</del>~~z~~\n"],
            ["a {/x/} {/y/}\n", "a *x* *y*\n"],
            ["{/x /}{/y/}\n", "*x* *y*\n"],
            ["{~x ~}{~y~}\n", "~~x~~ ~~y~~\n"],
            ["{~x ~}~y\n", "~~x~~ \\~y\n"],
            ["y~{~ x~}\n", "y\\~ ~~x~~\n"],
            ["{/x*/}{/~y/}\n", "*x\\**<em>\\~y</em>\n"],
            ["{/x~/}{*y*}\n", "*x\\~*<strong>y</strong>\n"],
            ["{~x!~}{~y~}\n", "~~x!~~<del>y</del>\n"],
        ];
    }

    #[DataProvider('adjacentRunRows')]
    public function testTheRightOfTwoTouchingRunsTakesItsElement(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    /**
     * @return array<array{string, string}>
     */
    public static function lineBlockRows(): array
    {
        // carve-js 0.1.17 test/non-breaking-space.test.ts, "renders the line-block indent as a real nbsp" (carve#7046).
        return [
            ["::: |\nflush\n  indented\n:::", "flush\\\n\u{00A0}\u{00A0}indented\n"],
            ["::: |\n\tx\n:::", "\u{00A0}\u{00A0}\u{00A0}\u{00A0}x\n"],
            ["::: |\n a  b\n:::", "\u{00A0}a\u{00A0}\u{00A0}b\n"],
            ["::: |\na b\n:::", "a b\n"],
            ["::: |\n  - x\n:::", "\u{00A0}\u{00A0}- x\n"],
            ["::: |\n  {*b*}  c\n:::", "\u{00A0}\u{00A0}**b**\u{00A0}\u{00A0}c\n"],
            ["::: |\nx\n\n  y\n:::", "x\\\n\\\n\u{00A0}\u{00A0}y\n"],
        ];
    }

    #[DataProvider('lineBlockRows')]
    public function testLineBlockSpacingKeepsItsColumns(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testInvisibleInlineBeforeLineBlockTextKeepsLeadingSpace(): void
    {
        $source = "::: |\n{%x%} y\n:::";
        self::assertSame("\u{00A0}y\n", Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testLineBlockNoBreakSpacesMatchTheHtmlRender(): void
    {
        $pads = [' ', '  ', "\t", " \t", '   '];
        $words = ['w', '{*b*}', '`c`', 'a_b', '- x', '#'];
        $checked = 0;
        foreach ($pads as $lead) {
            foreach ($pads as $gap) {
                foreach ($words as $word) {
                    $source = "::: |\n" . $lead . $word . $gap . $word . "\n:::";
                    $html = substr_count(Carve::render($source), '&nbsp;');
                    self::assertSame($html, substr_count(Carve::writeTo('markdown', Carve::parse($source)), "\u{00A0}"), $source);
                    $checked++;
                }
            }
        }
        self::assertSame(150, $checked);
    }

    public function testNestedMarksKeepTheSourceHierarchy(): void
    {
        // 0.1.18 tests/TestCase/Renderer/MarkdownNestedEmphasisTest.php::testMarkdownPreservesNestedEmphasis (carve#7048).
        $tree = Carve::parse('{*{/{/x/}/}*}');
        $markdown = Carve::writeTo('markdown', $tree);

        self::assertSame("**<em>*x*</em>**\n", $markdown);
        self::assertSame(self::sourceMarks(self::inlines($tree)), self::markTree($markdown));
    }

    public function testNestedMarkHierarchyAcrossNearbyShapes(): void
    {
        $marks = ['*', '/', '/', '*', '/'];
        $words = ['x', 'word', 'two words', 'alpha', '42'];
        $variants = 0;
        for ($depth = 2; $depth <= 5; $depth++) {
            for ($mask = 0; $mask < 25; $mask++) {
                foreach ($words as $word) {
                    $chain = [];
                    for ($at = 0; $at < $depth; $at++) {
                        $chain[] = $marks[($mask + $at * 2) % 5];
                    }
                    $source = ($mask % 2 === 0 ? 'a ' : '') . implode('', array_map(fn (string $m): string => '{' . $m, $chain))
                        . $word . $mask . implode('', array_map(fn (string $m): string => $m . '}', array_reverse($chain)))
                        . ($mask % 3 === 0 ? ' z' : '');
                    $tree = Carve::parse($source);
                    self::assertSame(
                        self::sourceMarks(self::inlines($tree)),
                        self::markTree(Carve::writeTo('markdown', $tree)),
                        $source,
                    );
                    $variants++;
                }
            }
        }
        self::assertSame(500, $variants);
    }

    public function testCodeBlockInATableCellExportsItsText(): void
    {
        // carve-js 0.1.17 test/a-block-cell-contributes-content-not-spelling.test.ts (carve-js#5814).
        $tree = json_decode(Carve::encodeTree(Carve::parse("|= H |\n| x |")), true, 512, JSON_THROW_ON_ERROR);
        foreach ($tree['children'][0]['children'] as $s => $section) {
            if ($section['type'] === 'table_body') {
                $tree['children'][0]['children'][$s]['children'][0]['children'][0]['children'] = [
                    ['type' => 'code_block', 'value' => "first\nsecond\n", 'syntax' => 'js'],
                ];
            }
        }
        $tree = Carve::decodeTree((string)json_encode($tree));

        self::assertSame("| H |\n| --- |\n| first second |\n", Carve::writeTo('markdown', $tree));
    }

    /**
     * The open and close order of strong and emphasis in a CommonMark render.
     */
    private static function markTree(string $markdown): string
    {
        $html = (string)(new CommonMarkConverter())->convert($markdown);
        preg_match_all('#<(/?)(em|strong)>#', $html, $matches, PREG_SET_ORDER);

        return implode(' ', array_map(
            fn (array $m): string => ($m[1] === '' ? '+' : '-') . ($m[2] === 'em' ? 'emph' : 'strong'),
            $matches,
        ));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private static function sourceMarks(array $nodes): string
    {
        $marks = [];
        foreach ($nodes as $node) {
            if ($node instanceof Emphasis || $node instanceof Strong) {
                $name = $node instanceof Emphasis ? 'emph' : 'strong';
                $marks[] = '+' . $name;
                $marks[] = self::sourceMarks($node->children);
                $marks[] = '-' . $name;
            }
        }

        return implode(' ', array_filter($marks, fn (string $m): bool => $m !== ''));
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private static function inlines(Document $tree): array
    {
        $first = $tree->children[0] ?? null;

        return $first instanceof Paragraph ? $first->children : [];
    }
}
