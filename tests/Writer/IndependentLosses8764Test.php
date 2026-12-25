<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8764: a value that no source holds keeps its report beside another loss (C2-W-117).
 */
final class IndependentLosses8764Test extends TestCase
{
    /**
     * @var string
     */
    private const CELL = '/children/1/children/0/children/1/children/0/children/0/value';

    /**
     * @return iterable<string, array{string}>
     */
    public static function changedValues(): iterable
    {
        yield 'U+0000' => ["b\n\0"];
        yield 'U+0000 without a line feed' => ["b\0"];
        yield 'a CR LF' => ["b\r\nc"];
    }

    #[DataProvider('changedValues')]
    public function testCellInANestedQuoteIsReportedBesideTheCodeSpans(string $value): void
    {
        $tree = new Document([new BlockQuote([$this->code(), new BlockQuote([$this->code(), $this->table($value)])])]);
        self::assertSame([
            'structure-unspellable /children/0/children/0/children/0',
            'structure-unspellable /children/0/children/1/children/0/children/0',
            'field-unspellable /children/0/children/1/children/1' . self::CELL,
        ], $this->losses($tree));
    }

    #[DataProvider('changedValues')]
    public function testCellIsReportedAndNotItsTable(string $value): void
    {
        self::assertSame([
            'structure-unspellable /children/0/children/0/children/0',
            'field-unspellable /children/0/children/1' . self::CELL,
        ], $this->losses(new Document([new BlockQuote([$this->code(), $this->table($value)])])));
    }

    public function testTextWithNulIsReportedBesideAnotherText(): void
    {
        $tree = new Document([$this->paragraph("b\0c"), $this->paragraph("b\r\nc")]);
        self::assertSame([
            'field-unspellable /children/0/children/0/value',
            'field-unspellable /children/1/children/0/value',
        ], $this->losses($tree));
    }

    public function testTextWithNulIsReportedAndNotItsParagraph(): void
    {
        self::assertSame([
            'field-unspellable /children/0/children/0/value',
            'structure-unspellable /children/1/children/0',
        ], $this->losses(new Document([$this->paragraph("b\0c"), $this->code()])));
    }

    public function testBlockThatACodeSpanTakesInKeepsItsReport(): void
    {
        $tree = new Document([new BlockQuote([$this->code("a\n\n```\n\nb"), $this->table('b c'), $this->paragraph('p')])]);
        $found = $this->losses($tree);
        self::assertContains('structure-unspellable /children/0/children/0/children/0', $found);
        self::assertContains('structure-unspellable /children/0/children/1', $found);
        self::assertContains('structure-unspellable /children/0/children/2', $found);
    }

    public function testBreakThatACodeSpanTakesInKeepsItsReport(): void
    {
        $inner = new BlockQuote([$this->code("a\n\n```\n\nb"), new ThematicBreak()]);
        $found = $this->losses(new Document([new BlockQuote([$this->code(), $inner])]));
        self::assertContains('structure-unspellable /children/0/children/1/children/1', $found);
    }

    public function testCodeSpanWithTheWordOfTheSecondWriteIsNoLoss(): void
    {
        $inner = new BlockQuote([$this->code(), $this->code('x')]);
        self::assertCount(2, $this->losses(new Document([new BlockQuote([$this->code(), $inner])])));
    }

    public function testBlockIsNotTakenForOneWithAnotherTarget(): void
    {
        $link = new Paragraph([new Link([new Text('l')], 'b')]);
        $found = $this->losses(new Document([$this->code("a\n\n[l](a)\n\n```\n\nb"), $link]));
        self::assertContains('structure-unspellable /children/1', $found);
    }

    public function testNodeThatOnlyTheWriteWithoutTheSpanLosesIsNoLoss(): void
    {
        $math = [new Math(false, 'q`'), new Code("a`b``c\n\nb"), new Math(false, 'goo`d')];
        self::assertNotContains('structure-unspellable /children/0/children/2', $this->losses(new Document([new Paragraph($math)])));
    }

    /**
     * C2-B-010: a lone CR is no line end, so the value reads back as it stands.
     */
    public function testLoneCarriageReturnIsNoLoss(): void
    {
        $tree = new Document([$this->code(), new BlockQuote([$this->table("x\ry\nz"), $this->paragraph("b\rc")])]);
        self::assertSame(['structure-unspellable /children/0/children/0'], $this->losses($tree));
        self::assertSame([], $this->losses(new Document([$this->paragraph("b\rc")])));
    }

    /**
     * @return list<string>
     */
    private function losses(Document $tree): array
    {
        $entries = Carve::writeWithDiagnostics($tree)->diagnostics;

        return array_values(array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $entries));
    }

    private function code(string $value = "a\n\nb"): Paragraph
    {
        return new Paragraph([new Code($value)]);
    }

    private function paragraph(string $value): Paragraph
    {
        return new Paragraph([new Text($value)]);
    }

    private function table(string $value): Table
    {
        $table = Carve::parse("{table}\n```csv\nA,B\n1,CELL\n```\n")->children[0];
        self::assertInstanceOf(Table::class, $table);
        $put = static function (Node $node) use (&$put, $value): ?Node {
            return $node instanceof CellParagraph && ($node->children[0] ?? null) instanceof Text && $node->children[0]->value === 'CELL'
                ? new CellParagraph([new Text($value)]) : (new NodeRead())->withEachNode($node, $put);
        };

        $changed = $put($table);
        self::assertInstanceOf(Table::class, $changed);

        return $changed;
    }
}
