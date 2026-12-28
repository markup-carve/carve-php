<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\TestCase;

/**
 * carve#8770, C2-W-117, C2-W-124: each node that a fence in a math span takes in is reported once, at its own path.
 */
final class TakenBlocks8770Test extends TestCase
{
    /**
     * @var string
     */
    private const FENCE = "a\n\n```\n\nb";

    /**
     * @var string
     */
    private const OUTER = 'structure-unspellable /children/0/children/0/children/0';

    /**
     * @var string
     */
    private const INNER = '/children/0/children/1/children';

    public function testBreakThatIsTakenIn(): void
    {
        self::assertSame([
            self::OUTER,
            'structure-unspellable ' . self::INNER . '/0/children/0',
            'structure-unspellable ' . self::INNER . '/1',
        ], $this->losses($this->nested($this->math(self::FENCE), new ThematicBreak())));
    }

    public function testEqualParagraphBeforeTheFenceIsNoLoss(): void
    {
        self::assertSame([
            self::OUTER,
            'structure-unspellable ' . self::INNER . '/1/children/0',
            'structure-unspellable ' . self::INNER . '/2',
        ], $this->losses($this->nested($this->text('same'), $this->math(self::FENCE), $this->text('same'))));
    }

    public function testParagraphThatTheTextOfTheSpanReadsBackAs(): void
    {
        self::assertSame([
            'structure-unspellable /children/0/children/0',
            'structure-unspellable /children/1',
        ], $this->losses(new Document([$this->math("a\n\nz\n\n```\n\nb"), $this->text('z')])));
    }

    public function testQuoteThatIsTakenInAsAWholeIsReportedOnce(): void
    {
        $quote = new BlockQuote([$this->text('a'), new BlockQuote([$this->text('b')])]);
        self::assertSame([
            'structure-unspellable /children/0/children/0',
            'structure-unspellable /children/1',
        ], $this->losses(new Document([$this->math(self::FENCE), $quote])));
    }

    public function testBlockBehindTheEndOfTheFenceIsNoLoss(): void
    {
        $fence = $this->math(self::FENCE);
        self::assertSame([
            'structure-unspellable /children/0/children/0',
            'structure-unspellable /children/1',
            'structure-unspellable /children/2/children/0',
        ], $this->losses(new Document([$fence, $this->text('a'), $fence, $this->text('a')])));
    }

    public function testTwoTextsThatReadBackAsOneAreNoLoss(): void
    {
        self::assertSame([
            self::OUTER,
            'structure-unspellable ' . self::INNER . '/0/children/0',
        ], $this->losses($this->nested($this->math(), $this->text('a', 'b'))));
    }

    public function testTextWithALineFeedIsReportedAndNotItsParagraph(): void
    {
        self::assertSame([
            self::OUTER,
            'structure-unspellable ' . self::INNER . '/0/children/0',
            'field-unspellable ' . self::INNER . '/1/children/0/value',
        ], $this->losses($this->nested($this->math(), $this->text("a\nb"))));
    }

    public function testMarkAroundASpanIsNotReported(): void
    {
        $strong = new Strong([new Math(false, "a\n\nb")]);
        self::assertSame([
            self::OUTER,
            'structure-unspellable /children/0/children/2/children/0',
        ], $this->losses(new Document([new Paragraph([$strong, new Text(' x '), $strong])])));
    }

    public function testBlockBesideASpanInATitleIsReported(): void
    {
        $div = new Div([$this->text('a')], title: [new Text('t '), new Math(false, "a\n\nb")]);
        $tree = new Document([$div, $this->math(self::FENCE), $this->text('b')]);
        $losses = $this->losses($tree);
        self::assertContains('structure-unspellable /children/1/children/0', $losses);
        self::assertContains('structure-unspellable /children/2', $losses);
    }

    public function testLineOfALineBlockThatIsTakenIn(): void
    {
        $lines = new LineBlock([new Line([new Math(false, "a\n\nb")]), new Line([new Text('second')])]);
        self::assertSame([
            'structure-unspellable /children/0/children/0',
            'structure-unspellable /children/1/children/0/children/0',
            'structure-unspellable /children/1/children/1',
        ], $this->losses(new Document([$this->math(self::FENCE), $lines])));
    }

    public function testFieldsAndLineFeedsThatALostBlockLosesByItself(): void
    {
        $lost = ['structure-unspellable /children/0/children/0', 'structure-unspellable /children/1'];
        $heading = new Heading([new Text('h')], 7);
        self::assertSame(
            [...$lost, 'field-unspellable /children/1/level'],
            $this->losses(new Document([$this->math(self::FENCE), $heading])),
        );
        $quote = new BlockQuote([$this->text('q')], caption: new Caption([$this->text("x\ny")]));
        self::assertSame(
            [...$lost, 'field-unspellable /children/1/caption/children/0/children/0/value'],
            $this->losses(new Document([$this->math(self::FENCE), $quote])),
        );
    }

    public function testBlocksBesideOneThatGivesNoBlockOrTwo(): void
    {
        $breaks = new Paragraph([new SoftBreak(), new SoftBreak()]);
        $tree = new Document([$this->text(''), $this->text('same'), $this->math(), $breaks]);
        self::assertNotContains('structure-unspellable /children/1', $this->losses($tree));
        $tree = new Document([$breaks, new BlockQuote([$this->math(self::FENCE), $this->text('hi')])]);
        self::assertContains('structure-unspellable /children/1/children/1', $this->losses($tree));
    }

    public function testBlocksOfAListThatAnEmptyParagraphSplits(): void
    {
        $items = [new ListItem([$this->text('one'), $this->text('')]), new ListItem([$this->text('two')])];
        $quote = new BlockQuote([new ListNode($items, new ListNodeMarkerBullet(BulletChar::Hyphen), ListSpacing::Loose)]);
        $tree = new Document([$quote, $this->math(self::FENCE), $quote]);
        self::assertContains('structure-unspellable /children/2', $this->losses($tree));
    }

    public function testSpanInAShortCaptionCountsNoLine(): void
    {
        $figure = new FigureGroup([$this->text('f')], caption: new Caption([$this->text('c')], short: [new Math(false, "a\n\nb")]));
        $tree = new Document([$figure, $this->math("c\n\nd"), $this->text("a\0b")]);
        $losses = $this->losses($tree);
        self::assertContains('field-unspellable /children/2/children/0/value', $losses);
        self::assertNotContains('structure-unspellable /children/2', $losses);
    }

    public function testDecodedArrayHasTheReportOfItsDocument(): void
    {
        $tree = $this->nested($this->text('same'), $this->math(self::FENCE), $this->text('same'));
        $array = json_decode(Carve::encodeTree($tree), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($array);
        self::assertSame($this->losses($tree), $this->paths(Writer::writeWithDiagnostics($array)));
    }

    /**
     * @return list<string>
     */
    private function losses(Document $tree): array
    {
        return $this->paths(Carve::writeWithDiagnostics($tree));
    }

    /**
     * @return list<string>
     */
    private function paths(WriteResult $written): array
    {
        $paths = array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics);

        return array_values($paths);
    }

    /**
     * A quote with a math span and a quote of `$children` in it.
     */
    private function nested(BlockContent ...$children): Document
    {
        return new Document([new BlockQuote([$this->math(), new BlockQuote(array_values($children))])]);
    }

    private function math(string $value = "a\n\nb"): Paragraph
    {
        return new Paragraph([new Math(false, $value)]);
    }

    private function text(string ...$values): Paragraph
    {
        return new Paragraph(array_map(static fn (string $value): Text => new Text($value), array_values($values)));
    }
}
