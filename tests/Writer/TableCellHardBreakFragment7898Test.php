<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-067, C2-I-102 (carve#7898): a hard break that ends a continuation fragment keeps the recorded rows, adds no
 * empty continuation row, and `fmt` writes the result again unchanged (C2-W-003).
 */
final class TableCellHardBreakFragment7898Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function formatted(): array
    {
        return [
            'ticket input' => ["|= a |\n+ | ba|= a |\n+ | ba\\  \\  |\n", "|= a |= |= |\n+ | ba | = a |\n+ | ba\\  \\  | |\n"],
            'terminal break in a continuation fragment' => ["|= a |\n+ | ba\\  |\n", "|= a |= |\n+ | ba\\  |\n"],
            'terminal break below another fragment' => ["| a | |\n+ | c |\n+ | d\\ |\n", "| a | |\n+ | c |\n+ | d\\  |\n"],
            'break before another fragment' => ["| a | b |\n+ | c\\ |\n+ | d |\n", "| a | b |\n+ | c\\ |\n+ | d |\n"],
            'fragment of only a break' => ["| a | b |\n+ | \\ |\n+ | d |\n", "| a | b |\n+ | \\ |\n+ | d |\n"],
            'cell of only a break' => ["|= | < a | < |\n+ \\ | | c |\n", "|= \\  | < a | < |\n+ | | c |\n"],
            'in a quote' => ["> | a | b |\n> +  z\\  \\  |\n> + ba |\n", "> | a | b |\n> + z\\  \\ | |\n> + ba | |\n"],
        ];
    }

    #[DataProvider('formatted')]
    public function testFormat(string $source, string $expected): void
    {
        $written = Carve::format($source);

        self::assertSame($expected, $written);
        self::assertSame(Carve::format($written), $written);
        self::assertSame(self::tree($source), self::tree($written));
    }

    private static function tree(string $source): string
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);

        return json_encode(self::withoutPositions($tree), JSON_THROW_ON_ERROR);
    }

    private static function withoutPositions(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        unset($node['pos'], $node['srcByteLength']);

        return array_map(self::withoutPositions(...), $node);
    }

    /**
     * C2-W-067, C2-L-020: a fragment in a row that its cell covers stays below that row.
     */
    public function testAFragmentOfACoveredRowKeepsItsRow(): void
    {
        foreach (
            [
                "|= Month |= Total |\n| January | 1 |\n| ^ | 2 |\n+ and so on | 3 |\n",
                "| a | b |\n+ c | |\n| ^ | d |\n+ e | f |\n",
                "| a | < | b |\n| ^ | < | c |\n+ | d | |\n",
                "| /a |\n| ^ |\n+ b/ |\n",
            ] as $source
        ) {
            self::assertSame($source, Carve::format($source));
        }
    }

    /**
     * C2-W-067: an edited cell that no longer spans the covered row takes its fragments on one line.
     */
    public function testJoinsAFragmentWhoseRowTheCellNoLongerSpans(): void
    {
        $parsed = Carve::parseWithLayout("| a | b |\n| c | ^ |\n+ | more |\n");
        $tree = json_decode(Carve::encodeTree($parsed->tree), false, 512, JSON_THROW_ON_ERROR);
        $row = $tree->children[0]->children[0]->children[1];
        $row->children = [$row->children[0]];
        $row->children[0]->colspan = 2;
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)), null, $parsed->layout);
        self::assertStringContainsString('| b more |', $written->source);
    }

    /**
     * C2-B-172: a longer run of marks ends the span, so the fragment goes to the row of its cell.
     */
    public function testJoinsAFragmentWhereALongerRunOfMarksEndsTheSpan(): void
    {
        $parsed = Carve::parseWithLayout("| a | < | b |\n| ^ | < | c |\n+ d | | |\n");
        $tree = json_decode(Carve::encodeTree($parsed->tree), false, 512, JSON_THROW_ON_ERROR);
        $mark = ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []];
        $tree->children[0]->children[0]->children[1]->children[2] = $mark;
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)), null, $parsed->layout);
        self::assertSame("| a d | < | b |\n| ^ | < | < |\n+ | | |\n", $written->source);
    }

    /**
     * C2-L-006: an edited text without the joining space of its record keeps every character.
     */
    public function testAnEditedTextWithoutTheJoiningSpaceIsNotSplit(): void
    {
        foreach (["| a |\n| ^ |\n+ b |\n" => "| äöü |\n| ^ |\n+ |\n", "| a |\n+ b |\n" => "| äöü |\n+ |\n"] as $source => $expected) {
            $parsed = Carve::parseWithLayout($source);
            $tree = Carve::decodeTree(str_replace('"value":"a b"', '"value":"äöü"', Carve::encodeTree($parsed->tree)));
            self::assertSame($expected, Carve::writeWithDiagnostics($tree, null, $parsed->layout)->source);
        }
    }

    /**
     * C2-L-006, C2-L-021: a fragment that would not read back with the text before it is joined.
     */
    public function testAnEditedFragmentThatWouldNotReadBackIsJoined(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $strong = ['type' => 'strong', 'children' => [$text('c')]];
        foreach (
            [
                ["| a |\n| ^ |\n+ b |\n", [$text('a  b')], "| a  b |\n| ^ |\n+ |\n"],
                ["| ab |\n| ^ |\n+ b |\n", [$text('a  b')], "| a  b |\n| ^ |\n+ |\n"],
                ["| a |\n+ b |\n", [$text('a  b')], "| a  b |\n+ |\n"],
                ["| a\\ |\n+ b |\n", [$text('ab')], "| ab |\n+ |\n"],
                ["| a\\ |\n| ^ |\n+ b |\n", [$text('a'), $strong, $text('b')], "| a{*c*}b |\n| ^ |\n+ |\n"],
            ] as [$source, $children, $expected]
        ) {
            $parsed = Carve::parseWithLayout($source);
            $tree = json_decode(Carve::encodeTree($parsed->tree), false, 512, JSON_THROW_ON_ERROR);
            $tree->children[0]->children[0]->children[0]->children[0]->children[0]->children = $children;
            $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)), null, $parsed->layout);
            self::assertSame($expected, $written->source);
            self::assertSame([], $written->diagnostics);
        }
    }

    /**
     * C2-L-006: only the unusable break is left out, so a line comment of the cell still ends.
     */
    public function testAnUnusableBreakKeepsTheOthers(): void
    {
        $parsed = Carve::parseWithLayout("| a %% hi |\n| ^ |\n+ b |\n+ c |\n");
        $tree = Carve::decodeTree(str_replace('" b c"', '" b  c"', Carve::encodeTree($parsed->tree)));
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);
        self::assertSame("| a %% hi |\n| ^ |\n+ b  c |\n+ |\n", $written->source);
        self::assertSame([], $written->diagnostics);

        $parsed = Carve::parseWithLayout("| %% x |\n+ a{*c*}\\ |\n+ b |\n");
        $tree = json_decode(Carve::encodeTree($parsed->tree), false, 512, JSON_THROW_ON_ERROR);
        $block = $tree->children[0]->children[0]->children[0]->children[0]->children[0];
        $block->children = array_values(array_filter($block->children, static fn (object $node): bool => $node->type !== 'strong'));
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)), null, $parsed->layout);
        self::assertSame("| %% x |\n+ a\\ |\n+ b |\n", $written->source);
        self::assertSame([], $written->diagnostics);
    }

    /**
     * C2-L-006: each recorded break of an edited text is checked by itself.
     */
    public function testEachRecordedBreakIsCheckedByItself(): void
    {
        foreach (
            [
                ["| a {% hi %} |\n| ^ |\n+ b |\n", '" b"', '"  b"', "| a {% hi %}  b |\n| ^ |\n+ |\n"],
                ["| a {% hi %} |\n+ b |\n", '" b"', '"  b"', "| a {% hi %}  b |\n+ |\n"],
                ["| a %% hi |\n+ b |\n+ c |\n+ d |\n", '" b c d"', '" b\u6f22"', "| a %% hi |\n+ b\u{6f22} |\n+ |\n+ |\n"],
            ] as [$source, $from, $to, $expected]
        ) {
            $parsed = Carve::parseWithLayout($source);
            $tree = Carve::decodeTree(str_replace($from, $to, Carve::encodeTree($parsed->tree)));
            $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);
            self::assertSame($expected, $written->source);
            self::assertSame([], $written->diagnostics);
        }
    }

    /**
     * C2-L-006: a wrap that claims the place of an unusable one, or names a text of another cell, is not used.
     */
    public function testUsesNoContradictoryWrap(): void
    {
        $first = '/children/0/children/0/children/0/children/0';
        $second = '/children/0/children/0/children/0/children/1';
        $text = '/children/0/children/0';
        foreach (
            [
                [
                    "| a |\n+ b |\n+ c |\n", '"a b c"', '"axb c"', "| axb c |\n",
                    [new LayoutNode($first, wraps: [new LayoutWrap(1, $first . $text, 2), new LayoutWrap(1, $first . $text, 4)])],
                ],
                [
                    "| a | xyz %% hi |\n+ b | more |\n", '"a b"', '"x y"', "| x y | xyz %% hi |\n+ | more |\n",
                    [
                        new LayoutNode($first, wraps: [new LayoutWrap(1, $second . $text, 2)]),
                        new LayoutNode($second, wraps: [new LayoutWrap(1, $second . '/children/0/children/2', 1)]),
                    ],
                ],
            ] as [$source, $from, $to, $expected, $nodes]
        ) {
            $tree = Carve::decodeTree(str_replace($from, $to, Carve::encodeTree(Carve::parse($source))));
            $layout = Carve::parseWithLayout($source)->layout->withNodes($nodes);
            self::assertSame($expected, Carve::write($tree, null, $layout));
        }
    }

    /**
     * C2-L-006: a text without its joining space still leaves the line of the comment before it. The space that the new row
     * adds is reported.
     */
    public function testATextWithoutItsJoiningSpaceLeavesTheLineOfAComment(): void
    {
        foreach (
            [
                ["| %% x |\n+ a\\ |\n+ b |\n", '" a"', '"äö b"', "| %% x |\n+ äö b\\ |\n+ b |\n"],
                ["| a %% hi |\n| ^ |\n+ b |\n+ c |\n", '" b c"', '"xyz"', "| a %% hi |\n| ^ |\n+ xyz |\n+ |\n"],
                ["| a {% hi %} |\n+ b |\n", '" b"', '"xyz"', "| a {% hi %}xyz |\n+ |\n"],
            ] as [$source, $from, $to, $expected]
        ) {
            $parsed = Carve::parseWithLayout($source);
            $tree = Carve::decodeTree(str_replace($from, $to, Carve::encodeTree($parsed->tree)));
            $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);
            self::assertSame($expected, $written->source);
            self::assertSame(str_contains($source, '%%'), $written->diagnostics !== []);
        }
    }
}
