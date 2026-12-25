<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-161, C2-W-091: adjacent texts are written as the one text they equal (carve#8669).
 */
final class SplitTexts8669Test extends TestCase
{
    /**
     * @param list<string> $values
     * @param string $source
     */
    #[DataProvider('runs')]
    public function testSplitTextsHaveTheSourceOfTheJoinedText(array $values, string $source): void
    {
        $split = array_map(static fn (string $value): Text => new Text($value), $values);
        $texts = [$split, [new Text(implode('', $values))]];
        foreach ($texts as $nodes) {
            self::assertSame([$source . "\n", []], self::written(new Paragraph($nodes)));
            self::assertSame(['= ' . $source . "\n", []], self::written(new Heading($nodes, 1)));
            self::assertSame(["z\n" . $source . "\n", []], self::written(new Paragraph([new Text('z'), new SoftBreak(), ...$nodes])));
            self::assertSame(['a {*' . $source . "*}b\n", []], self::written(
                new Paragraph([new Text('a '), new Strong($nodes), new Text('b')]),
            ));
        }
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function runs(): iterable
    {
        yield 'brackets' => [['[a]', '(u)'], '\\[a](u)'];
        yield 'a comment opener' => [['a %', '% b'], 'a \\%% b'];
        yield 'dots' => [['.', '..'], '\\...'];
        yield 'hyphens around an empty text' => [['-', '', '--'], '-\\--'];
        yield 'four hyphens' => [['-', '-', '-', '-'], '-\\--\\-'];
    }

    public function testATableTakesTheFormOfTheJoinedCells(): void
    {
        $cell = static fn (Text ...$texts): TableCell => new TableCell([new CellParagraph(array_values($texts))], false);
        $row = new TableRow([$cell(new Text('a'), new Text(' ')), $cell(new Text(' b'))]);

        self::assertSame(
            ["{table header-rows=0}\n```csv\na , b\n```\n", []],
            self::written(new Table([new TableBody([$row])], [new TableColumn(), new TableColumn()])),
        );
    }

    public function testALossNamesTheTextThatChanged(): void
    {
        $comment = new Comment(CommentForm::Line, 'c');
        foreach (['x', '^['] as $first) {
            self::assertSame(
                [
                    "a %% c{$first}y\n\nb\n", [
                        'field-unspellable /children/0/children/1/value',
                        'field-unspellable /children/0/children/2/value',
                        'field-unspellable /children/0/children/3/value',
                    ],
                ],
                self::written(
                    new Paragraph([new Text('a'), $comment, new Text($first), new Text('y')]),
                    new Paragraph([new Text('b')]),
                ),
            );
        }
    }

    public function testALossOfALaterTextIsKeptWhereTheJoinedTextHasAnotherForm(): void
    {
        self::assertSame(
            [
                "a %% ok[a](u)\n",
                [
                    'field-unspellable /children/0/children/1/value',
                    'field-unspellable /children/0/children/2/value',
                    'field-unspellable /children/0/children/3/value',
                ],
            ],
            self::written(new Paragraph([new Text('a'), new Comment(CommentForm::Line, 'ok'), new Text('[a]'), new Text('(u)')])),
        );
    }

    /**
     * @param list<string> $values
     * @param int $at The text that holds the wrap.
     * @param int $offset
     */
    #[TestWith([['a b '], 0, 4])]
    #[TestWith([['a ', 'b c'], 1, 2])]
    #[TestWith([['a b ', 'c'], 1, 0])]
    #[TestWith([['a', ' b', ' c'], 2, 1])]
    #[TestWith([['a', '', ' b c'], 2, 3])]
    public function testAContinuationRowStaysAtItsText(array $values, int $at, int $offset): void
    {
        $values[0] .= count($values) === 1 ? 'c' : '';
        $source = "| a b |\n+ c |\n";
        $parsed = Carve::parseWithLayout($source);
        $texts = array_map(static fn (string $value): Text => new Text($value), $values);
        $cell = new TableCell([new CellParagraph($texts)], false);
        $tree = new Document([new Table([new TableBody([new TableRow([$cell])])], [new TableColumn()])]);
        $nodes = array_map(static fn (LayoutNode $node): LayoutNode => $node->wraps === null ? $node : $node->withWraps([
            new LayoutWrap(1, $node->path . '/children/0/children/' . $at, $offset),
        ]), $parsed->layout->nodes);

        self::assertSame($source, Carve::write($tree, null, $parsed->layout->withNodes($nodes)));
    }

    /**
     * @return array{string, list<string>}
     */
    private static function written(Paragraph|Heading|Table ...$blocks): array
    {
        $written = Carve::writeWithDiagnostics(new Document(array_values($blocks)));

        return [
            $written->source,
            array_values(array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics)),
        ];
    }
}
