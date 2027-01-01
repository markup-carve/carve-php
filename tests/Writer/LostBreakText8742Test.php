<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: the text behind a break that does not read back keeps its escapes, and each lost node is reported
 * (carve#8742).
 */
final class LostBreakText8742Test extends TestCase
{
    /**
     * @return iterable<string, array{\MarkupCarve\Carve\Ast\Node, string, list<string>}>
     */
    public static function lineBlocks(): iterable
    {
        [$hard, $b] = [new HardBreak(), new Text('*b*')];

        yield 'the line goes on behind the break' => [self::line($hard, new Text('a--')), "::: |\n\\\na-\\-\n:::\n", ['/0/0/0']];
        yield 'two breaks' => [self::line($hard, new HardBreak(), $b), "::: |\n\\\n\\\n\\*b*\n:::\n", ['/0/0/0', '/0/0/1']];
        yield 'a break in small caps, which are lost' => [
            self::line(new SmallCaps([$hard, new Text('b')])),
            "::: |\n\\\nb\n:::\n",
            ['/0/0/0'],
        ];

        yield 'a break before an omitted soft break' => [
            new LineBlock([new Line([$hard, new SoftBreak()]), new Line([$b])]),
            "::: |\n\\\n\\*b*\n:::\n",
            ['/0/0/1'],
        ];

        yield 'a break at the end of its line' => [
            new LineBlock([new Line([$hard]), new Line([$b])]),
            "::: |\n\\\n\\*b*\n:::\n",
            [],
        ];
    }

    /**
     * @return iterable<string, array{\MarkupCarve\Carve\Ast\Node, string, list<string>}>
     */
    public static function lists(): iterable
    {
        [$soft, $a, $c] = [new SoftBreak(), new Text('*a*'), new Text('*c*')];
        $term = static fn (Text|SoftBreak|HardBreak ...$children): DefinitionTerm => new DefinitionTerm(array_values($children));
        $entry = static fn (Paragraph ...$blocks): DefinitionDescription => new DefinitionDescription(array_values($blocks));
        $b = $entry(new Paragraph([new Text('*b*')]));
        $k = $term(new Text('k'));

        yield 'a blank line in a term' => [
            new DefinitionList([$term(new Text('x'), new HardBreak(), $soft, $a), $b, $term($c)]),
            ":: x\\\n\n   \\*a*\n: \\*b*\n:: \\*c*\n",
            ['/0/0/2', '/0/1', '/0/2'],
        ];

        yield 'two blank lines in a term' => [
            new DefinitionList([$term(new Text('x'), $soft, $soft, $a, $soft, $soft, $c), $b]),
            ":: x\n\n   \\*a*\n\n   \\*c*\n: \\*b*\n",
            ['/0/0/2', '/0/0/5', '/0/1'],
        ];

        yield 'a description of a soft break' => [
            new DefinitionList([$k, $entry(new Paragraph([$soft])), $term($a)]),
            ":: k\n: %%\n:: \\*a*\n",
            ['/0/1', '/0/1/0/0'],
        ];

        yield 'an empty description' => [
            new DefinitionList([$k, $entry(new Paragraph([new Text('')])), $term($a)]),
            ":: k\n: %%\n:: \\*a*\n",
            ['/0/1', '/0/1/0'],
        ];

        yield 'a soft break that starts a description' => [
            new DefinitionList([$k, $entry(new Paragraph([$soft, $c])), $term($a)]),
            ":: k\n: \\*c*\n:: \\*a*\n",
            ['/0/1/0/0'],
        ];

        yield 'an empty description behind another one' => [
            new DefinitionList([$k, $b, $entry(new Paragraph([$soft])), $term($c), $b]),
            ":: k\n: \\*b*\n: %%\n:: \\*c*\n: \\*b*\n",
            ['/0/2', '/0/2/0/0'],
        ];

        $quote = new DefinitionDescription([new BlockQuote([new Paragraph([$a])])]);

        yield 'a soft break that starts a description behind a quote' => [
            new DefinitionList([$k, $quote, $entry(new Paragraph([$soft, $c])), $b]),
            ":: k\n: > \\*a*\n: \\*c*\n: \\*b*\n",
            ['/0/2/0/0'],
        ];

        yield 'a quote behind a term with a lost break' => [
            new DefinitionList([$term($soft, $c), $quote, $b]),
            ":: \\*c*\n: > \\*a*\n: \\*b*\n",
            ['/0/0/0'],
        ];

        yield 'a comment behind a term with a lost break' => [
            new DefinitionList([$term($soft, $c), $b, new Comment(CommentForm::Line, 'c'), $b]),
            ":: \\*c*\n: \\*b*\n\n%% c\n: \\*b*\n",
            ['/0/0/0', '/0/2'],
        ];

        yield 'attributes of a description' => [
            new DefinitionList([$term($soft, $c), $b, $entry(new Paragraph([$a], attrs: new Attributes(id: 'b')))]),
            ":: \\*c*\n: \\*b*\n: {#b}\n  \\*a*\n",
            ['/0/0/0'],
        ];

        yield 'a paragraph without children, which is left out' => [
            new DefinitionList([$k, $entry(new Paragraph([]), new Paragraph([$c])), $term($a)]),
            ":: k\n: \\*c*\n:: \\*a*\n",
            ['/0/1/0'],
        ];

        yield 'a heading without content above an empty description' => [
            new DefinitionList([
                $k,
                new DefinitionDescription([new Paragraph([$c]), new Heading([$soft], 1)]),
                $entry(new Paragraph([$soft])),
                $term($a),
            ]),
            ":: k\n: \\*c*\n: %%\n:: \\*a*\n",
            ['/0/1/1', '/0/2', '/0/2/0/0'],
        ];

        yield 'a heading without content before a soft break' => [
            new DefinitionList([$k, new DefinitionDescription([new Heading([$soft], 1), new Paragraph([$soft, $c])])]),
            ":: k\n: \\*c*\n",
            ['/0/1/0', '/0/1/1/0'],
        ];

        yield 'soft breaks at the end of a description' => [
            new DefinitionList([$k, $entry(new Paragraph([$soft, $soft])), $term($a)]),
            ":: k\n: %%\n:: \\*a*\n",
            ['/0/1', '/0/1/0/0', '/0/1/0/1'],
        ];

        yield 'a first term that starts with the break' => [
            new DefinitionList([$term($soft, $a), $b]),
            ":: \\*a*\n: \\*b*\n",
            ['/0/0/0'],
        ];

        yield 'a first term of a soft break' => [new DefinitionList([$term($soft), $b]), ":: %%\n: \\*b*\n", ['/0/0']];
        yield 'an empty first term' => [new DefinitionList([$term(new Text('')), $k, $b]), ":: %%\n:: k\n: \\*b*\n", ['/0/0']];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param string $source
     * @param list<string> $lost The paths of the losses without `children`.
     */
    #[DataProvider('lineBlocks')]
    #[DataProvider('lists')]
    public function testKeepsTheEscapesBehindTheBreak(Node $block, string $source, array $lost): void
    {
        $written = Carve::writeWithDiagnostics(new Document([$block]));

        self::assertSame($source, $written->source);
        self::assertSame($lost, array_map(
            static fn (Diagnostic $entry): string => str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
        self::assertSame([], array_diff($written->codes(), ['structure-unspellable']));
    }

    public function testKeepsTheTextOfALongList(): void
    {
        $count = 500;
        $b = new DefinitionDescription([new Paragraph([new Text('*b*')])]);
        $empty = new DefinitionDescription([new Paragraph([new SoftBreak()])]);
        $list = new DefinitionList([new DefinitionTerm([new Text('k')]), $empty, ...array_fill(0, $count, $b)]);
        $written = Carve::writeWithDiagnostics(new Document([new BlockQuote([$list])]));

        self::assertSame("> :: k\n> : %%\n" . str_repeat("> : \\*b*\n", $count), $written->source);
        self::assertCount(2, $written->diagnostics);
    }

    private static function line(Text|HardBreak|SmallCaps ...$children): LineBlock
    {
        return new LineBlock([new Line(array_values($children))]);
    }

    /**
     * A break that joins the marker of a lost entry to the line above is written by the probes of the comparison too.
     */
    public function testWritesTheBreaksOfALostEntry(): void
    {
        $tree = Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"definition_list","children":['
            . '{"type":"definition_term","children":[{"type":"text","value":"x"}]},{"type":"definition_term","children":[]},'
            . '{"type":"definition_description","children":[{"type":"definition_list","children":['
            . '{"type":"definition_description","children":[]},'
            . '{"type":"definition_term","children":[{"type":"text","value":"a\\t\\r"},{"type":"soft_break"}]},'
            . '{"type":"definition_description","children":[{"type":"paragraph","children":['
            . '{"type":"emphasis","children":[{"type":"text","value":"^[a]^[[a]`"}]}]}]}]},'
            . '{"type":"definition_list","children":[{"type":"definition_term","children":['
            . '{"type":"span","attrs":{"keyValues":[["k","v"]]},"children":[{"type":"text","value":"^{t=\\"^[\\"}^[a]"}]}]}]}]}]}]}',
        );

        self::assertStringContainsString(':: x', Carve::writeWithDiagnostics($tree)->source);
    }
}
