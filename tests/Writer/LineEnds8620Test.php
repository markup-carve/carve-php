<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-022, C2-W-151: no blank ends a line of the output, and one line ending ends it (carve#8461, carve#8566, carve#8620).
 */
final class LineEnds8620Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<int>}> The value, the source and the lost children.
     */
    public static function comments(): iterable
    {
        yield 'line feed at the end' => ["hi\n", "A %% hi\n", [1]];
        yield 'two line feeds at the end' => ["hi\n\n", "A %% hi\n", [1]];
        yield 'only a line feed' => ["\n", "A %%\n", [1]];
        yield 'line feed inside' => ["hi\nz", "A %% hi z\n", [1]];
        yield 'blank at the end' => ['hi ', "A %% hi\n", [1]];
        yield 'no line feed' => ['hi', "A %% hi\n", []];
    }

    /**
     * @param string $value
     * @param string $source
     * @param list<int> $lost
     */
    #[DataProvider('comments')]
    public function testACommentEndsItsLineWithoutABlank(string $value, string $source, array $lost): void
    {
        $children = [new Text('A'), new Comment(CommentForm::Line, $value)];
        $losses = static fn (string $path): array => array_map(
            static fn (int $at): string => "field-unspellable $path/children/$at/value",
            $lost,
        );

        self::assertSame([$source, $losses('/children/0')], $this->written(new Paragraph($children)));
        self::assertSame(['= ' . $source, $losses('/children/0')], $this->written(new Heading($children, 1)));
        self::assertSame(
            ['> ' . $source, $losses('/children/0/children/0')],
            $this->written(new BlockQuote([new Paragraph($children)])),
        );
        self::assertSame(
            [$source . "x\n", $losses('/children/0')],
            $this->written(new Paragraph([...$children, new SoftBreak(), new Text('x')])),
        );
        self::assertSame(
            [$source, $losses('/children/0')],
            $this->written(new Paragraph([...$children, new Text('  ')])),
        );
    }

    public function testTheBlankStaysInsideALine(): void
    {
        $comment = new Comment(CommentForm::Line, "hi\n");

        self::assertSame(
            ["A %% hi x\n", ['field-unspellable /children/0/children/1/value', 'field-unspellable /children/0/children/2/value']],
            $this->written(new Paragraph([new Text('A'), $comment, new Text('x')])),
        );
    }

    public function testEmptiedParagraphsAtTheEndLeaveNoBlankLines(): void
    {
        $text = new Paragraph([new Text('d')]);
        $emptied = [
            'text' => new Paragraph([new Text('')]),
            'strong' => new Paragraph([new Strong([])]),
        ];
        foreach ($emptied as $empty) {
            $losses = ['structure-unspellable /children/1/children/0', 'structure-unspellable /children/2/children/0'];
            self::assertSame(["d\n", [$losses[0]]], $this->written($text, $empty));
            self::assertSame(["d\n", $losses], $this->written($text, $empty, $empty));
        }
        self::assertSame(["\n", ['structure-unspellable /children/0/children/0']], $this->written($emptied['text']));
    }

    public function testABlankWithADirectionIsDroppedAtTheEndOfItsLine(): void
    {
        $lost = ['field-unspellable /children/0/children/0/value', 'field-unspellable /children/0/children/2/dir'];
        $blank = [new Text(' a'), new Text(' b '), new Text(' ', dir: Dir::Rtl)];

        self::assertSame([" a b\nz\n", $lost], $this->written(new Paragraph([...$blank, new SoftBreak(), new Text('z')])));
        self::assertSame([" a b\n", $lost], $this->written(new Paragraph($blank)));
    }

    public function testABlankBeforeABreakAndACommentInACellIsNoLoss(): void
    {
        $cells = [
            [new Text(' a'), new Text(' b '), new SoftBreak(), new Comment(CommentForm::Line, 'hi')],
            [new Code('c')],
        ];
        $table = new Table(
            [
                new TableBody([
                    new TableRow(array_map(
                        static fn (array $children): TableCell => new TableCell([new CellParagraph($children)], false),
                        $cells,
                    )),
                ]),
            ],
            [new TableColumn(), new TableColumn()],
        );

        $cell = '/children/0/children/0/children/0/children/0/children/0/children';
        self::assertSame(
            ["|  a b %% hi | `c` |\n", ["field-unspellable $cell/0/value", "structure-unspellable $cell/2"]],
            $this->written($table),
        );
    }

    public function testAnAttributedFallbackIsWrittenLikeOneWithoutAttributes(): void
    {
        $lost = 'structure-unspellable /children/0/children/1';
        $around = static fn (InlineExtension $node, Code|Text $before, Text $behind): Paragraph => new Paragraph([$before, $node, $behind]);
        $extension = static fn (array $fallback): InlineExtension => new InlineExtension(
            children: [],
            name: 'x.own',
            attrs: new Attributes(classes: ['k']),
            lang: 'fr',
            version: '1',
            fallback: $fallback,
        );

        self::assertSame(["a b{.q}\n", [$lost]], $this->written($around($extension([new Text('b')]), new Text('a '), new Text('{.q}'))));
        self::assertSame(["`c`x*\n", [$lost]], $this->written($around($extension([new Text('x')]), new Code('c'), new Text('*'))));
        self::assertSame(["a\n", [$lost]], $this->written($around($extension([]), new Text('a'), new Text(''))));
    }

    public function testABlankInTheContentOfARegisteredExtensionStays(): void
    {
        $extension = new ExtensionDefinition(
            'm.item',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'item'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                children: [new Paragraph([new Text('b ')])],
                name: 'm.item',
                version: '1',
                fallback: [new Paragraph([new Text('f')])],
            ),
        );
        $options = new Options(extensions: [$extension]);
        $source = "::: item\nx\n:::\n";
        $result = Carve::writeWithDiagnostics(Carve::parse($source, $options), $options);

        self::assertSame([$source, []], [$result->source, $result->diagnostics]);
    }

    public function testAnAttributedFallbackEndsTheLineOfWhatFollowsIt(): void
    {
        $extension = static fn (SoftBreak|Text $fallback): InlineExtension => new InlineExtension(
            children: [],
            name: 'x.own',
            attrs: new Attributes(classes: ['k']),
            version: '1',
            fallback: [$fallback],
        );
        $lost = 'structure-unspellable /children/0/children/1';

        self::assertSame(
            ["x\n\nb\n", [$lost, 'structure-unspellable /children/0/children/2']],
            $this->written(new Paragraph([new Text('x'), $extension(new SoftBreak()), new SoftBreak(), new Text('b')])),
        );
        self::assertSame(
            ["xb\n", ['field-unspellable /children/0/children/0/lang', $lost]],
            $this->written(new Paragraph([new Text('x', lang: 'fr'), $extension(new Text('b '))])),
        );
    }

    public function testADirectionInTheSlotOfALostBlockIsReported(): void
    {
        $inner = new InlineExtension(children: [], name: 'x.own', version: '1', fallback: [new Text('b')], dir: Dir::Rtl);
        $block = new BlockExtension(
            children: [],
            name: 'x.box',
            fallback: [new Paragraph([new Text('f')])],
            version: '1',
            slots: new NodeSlots(['s' => [new Paragraph([$inner])]]),
        );

        self::assertSame(
            ["f\n", ['structure-unspellable /children/0', 'field-unspellable /children/0/slots/s/0/children/0/dir']],
            $this->written($block),
        );
    }

    public function testAnEmptyTextBehindACommentDoesNotEndItsLine(): void
    {
        $comment = new Comment(CommentForm::Line, "hi\n");

        self::assertSame(
            "x %% hi `b`\n",
            $this->written(new Paragraph([new Text('x'), $comment, new Text(''), new Code('b')]))[0],
        );
    }

    /**
     * @return array{string, list<string>}
     */
    private function written(BlockExtension|BlockQuote|Heading|Paragraph|Table ...$blocks): array
    {
        $result = Writer::writeWithDiagnostics(new Document(array_values($blocks)));

        return [
            $result->source, array_map(
                static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
                array_values($result->diagnostics),
            ),
        ];
    }

    /**
     * A text of blanks that ends the line takes the blanks of the text before it along, with or without a loss.
     */
    public function testBlanksInSeveralTextsEndNoLine(): void
    {
        $blanks = [new Text('x '), new Text(' '), new Text("\t")];
        $write = static fn (Paragraph|Heading $block): string => Writer::writeWithDiagnostics(new Document([$block]))->source;

        $this->assertSame("x\n", $write(new Paragraph($blanks)));
        $this->assertSame("== x\n", $write(new Heading($blanks, 2)));
        $this->assertSame("x\nend\n", $write(new Paragraph([...$blanks, new SoftBreak(), new Text('end')])));
        $this->assertSame("*x\nend*\n", $write(new Paragraph([new Strong([...$blanks, new SoftBreak(), new Text('end')])])));
        $this->assertSame("x  \t`c`\n", $write(new Paragraph([...$blanks, new Code('c')])));
    }
}
