<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Layout\LayoutNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a block keeps its authored fallback after a block before it was removed from the tree (carve-js#6705).
 */
final class LayoutAfterRemovedBlockTest extends TestCase
{
    /**
     * @var string
     */
    private const NOTE = "[^a]: *a \\---->\n{*\n- (*\n";

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function documents(): array
    {
        $documents = [];
        foreach ([true, false] as $positions) {
            $name = $positions ? 'positions' : 'no positions';
            $documents["paragraph removed, {$name}"] = ["top\n\n", self::NOTE, $positions];
            $documents["note with lazy lines removed, {$name}"] = ["[^b]: other\n {*\n- (*\n\n", self::NOTE, $positions];
            $documents["equal block removed, {$name}"] = [self::NOTE . "\n", self::NOTE, $positions];
            $documents["list kept, {$name}"] = ["x\n\n", "- *a \\---->\n  {*\n- (*\n", $positions];
        }

        return $documents;
    }

    #[DataProvider('documents')]
    public function testTheBlockKeepsItsSpelling(string $removed, string $kept, bool $positions): void
    {
        $parsed = Carve::parseWithLayout($removed . $kept, null, $positions);
        $tree = $parsed->tree->withChildren(array_slice($parsed->tree->children, 1));
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame($kept, $written->source);
    }

    public function testAnEditedBlockKeepsItsTitleSpelling(): void
    {
        $title = "::: warning \"\\---->\"\nold\n:::\n";
        $parsed = Carve::parseWithLayout($title . "\nlast\n", null, false);
        $host = $parsed->tree->children[0];
        self::assertInstanceOf(Admonition::class, $host);
        $tree = $parsed->tree->withChildren([$host->withChildren([new Paragraph([new Text('new')])])]);
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame(str_replace('old', 'new', $title), $written->source);
    }

    public function testPositionsOfAnotherSourceAreNotUsed(): void
    {
        $title = "\n\n::: warning \"\\---->\"\nold\n:::\n";
        $tree = Carve::parse('a longer lead' . $title);
        $written = Carve::writeWithDiagnostics($tree, null, Carve::parseWithLayout('lead' . $title)->layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame('a longer lead' . $title, $written->source);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function leads(): array
    {
        return ['other lead' => ['x'], 'same lead' => ['']];
    }

    #[DataProvider('leads')]
    public function testAPositionAtAnotherBlockOfTheLayoutIsNotUsed(string $fill): void
    {
        $title = "::: warning \"\\---->\"\nold\n:::\n";
        $layout = Carve::parseWithLayout("lead\n\n{$title}\n::: warning \"other\"\nold!\n:::\n")->layout;
        $size = strlen("lead\n\n{$title}\n");
        $source = ($fill === '' ? str_pad('lead', $size, "\n") : str_pad('', $size - 2, $fill) . "\n\n") . $title;
        $written = Carve::writeWithDiagnostics(Carve::parse($source), null, $layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame((string)preg_replace('/\n{3,}/', "\n\n", $source), $written->source);
    }

    public function testABlockWithoutPositionTakesNoSpanOfAPositionedSibling(): void
    {
        $notes = self::NOTE . "\n" . str_replace("\n{*", "\n {*", self::NOTE);
        foreach ([[$notes . "\nlast\n", 0], ["first\n\n" . $notes, 1]] as [$source, $from]) {
            $parsed = Carve::parseWithLayout($source);
            $children = array_slice($parsed->tree->children, $from, 2);
            $children[1] = $children[1]->withPos(null);
            $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout);

            self::assertSame([], $written->diagnostics);
            self::assertSame($notes, $written->source);
        }
    }

    public function testAnEditedBlockAloneAtAnotherBlockOfTheLayoutKeepsItsTitle(): void
    {
        $title = "::: warning \"\\---->\"\nold\n:::\n";
        $layout = Carve::parseWithLayout("{$title}\n::: warning \"other\"\nold!\n:::\n")->layout;
        $edited = str_replace('old', 'new', $title);
        $tree = Carve::parse(str_repeat("\n", strlen($title) + 1) . $edited);
        $written = Carve::writeWithDiagnostics($tree, null, $layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame($edited, $written->source);
    }

    #[DataProvider('positions')]
    public function testAnEditedBlockTakesNoSpanOfASibling(bool $positions): void
    {
        $second = str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout(str_replace('[^a]', '[^b]', self::NOTE) . "\n" . $second . "\nlast\n", null, $positions);
        $children = array_slice($parsed->tree->children, 0, 2);
        self::assertInstanceOf(Footnote::class, $children[0]);
        $children[0] = $children[0]->withKey('a');
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout);

        self::assertStringEndsWith("\n\n" . $second, $written->source);
        self::assertStringNotContainsString("\n {*", substr($written->source, 0, -strlen($second)));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function positions(): array
    {
        return ['positions' => [true], 'no positions' => [false]];
    }

    #[DataProvider('positions')]
    public function testEqualBlocksKeepTheirOrder(bool $positions): void
    {
        $notes = self::NOTE . "\n" . str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout("first\n\n" . $notes, null, $positions);
        $tree = $parsed->tree->withChildren(array_slice($parsed->tree->children, 1));

        self::assertSame($notes, Carve::writeWithDiagnostics($tree, null, $parsed->layout)->source);
    }

    public function testAnEditedBlockBeforeTwoEqualBlocksTakesNoSpanOfThem(): void
    {
        $notes = str_replace("\n{*", "\n {*", self::NOTE) . "\n" . self::NOTE;
        $parsed = Carve::parseWithLayout(str_replace('[^a]', '[^b]', self::NOTE) . "\n" . $notes . "\nlast\n", null, false);
        $children = array_slice($parsed->tree->children, 0, 3);
        self::assertInstanceOf(Footnote::class, $children[0]);
        $children[0] = $children[0]->withKey('a');
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout);

        self::assertStringEndsWith("\n\n" . $notes, $written->source);
        self::assertStringNotContainsString("\n {*", substr($written->source, 0, -strlen($notes)));
    }

    public function testALayoutWithoutTheSpanOfOneBlockStillPlacesTheOthers(): void
    {
        $notes = self::NOTE . "\n" . str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout("lead\n\n" . $notes . "\nlast\n");
        $nodes = array_map(
            static fn (LayoutNode $node): LayoutNode => $node->path === '/children/0' ? $node->withByteRange(null, null) : $node,
            $parsed->layout->nodes,
        );
        $children = array_slice($parsed->tree->children, 0, 3);
        $children[2] = $children[2]->withPos(null);
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout->withNodes($nodes));

        self::assertSame("lead\n\n" . $notes, $written->source);
    }

    public function testEditedBlocksKeepTheSpanOfTheirPath(): void
    {
        $indented = str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout(str_replace('[^a]', '[^b]', self::NOTE) . "\n" . $indented . "\nlast\n", null, false);
        $children = array_slice($parsed->tree->children, 0, 2);
        self::assertInstanceOf(Footnote::class, $children[0]);
        self::assertInstanceOf(Footnote::class, $children[1]);
        $tree = $parsed->tree->withChildren([$children[0]->withKey('a'), $children[1]->withKey('c')]);
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout)->source;

        self::assertSame(1, substr_count($written, "\n {*"));
        self::assertGreaterThan(strpos($written, '[^c]'), strpos($written, "\n {*"));
    }

    public function testAnEditedBlockTakesNoSpanBehindAPositionedSibling(): void
    {
        $indented = str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout(str_replace('[^a]', '[^b]', self::NOTE) . "\n" . self::NOTE . "\n" . $indented);
        $children = array_slice($parsed->tree->children, 0, 2);
        self::assertInstanceOf(Footnote::class, $children[0]);
        $children[0] = $children[0]->withKey('a')->withPos(null);
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout);

        self::assertStringNotContainsString("\n {*", $written->source);
    }

    #[DataProvider('positions')]
    public function testARemovedBlockIsSeenWithoutTheSpanOfTheLastOne(bool $positions): void
    {
        $parsed = Carve::parseWithLayout("lead\n\n" . self::NOTE . "\nlast\n", null, $positions);
        $nodes = array_map(
            static fn (LayoutNode $node): LayoutNode => $node->path === '/children/2' ? $node->withByteRange(null, null) : $node,
            $parsed->layout->nodes,
        );
        $tree = $parsed->tree->withChildren(array_slice($parsed->tree->children, 1));
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout->withNodes($nodes));

        self::assertSame([], $written->diagnostics);
        self::assertSame(self::NOTE . "\nlast\n", $written->source);
    }

    #[DataProvider('positions')]
    public function testAGroupWithARemovedBlockInsideKeepsTheSpanOfItsPaths(bool $positions): void
    {
        $list = ":: t\n: d\n\n";
        $tail = "\\---->\n\n| x |\n^ \\---->\n";
        $parsed = Carve::parseWithLayout("{$list}{$tail}\n{$list}removed\n\n{$tail}", null, $positions);
        $children = $parsed->tree->children;
        $tree = $parsed->tree->withChildren([$children[3], $children[5], $children[6]]);
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame($list . $tail, $written->source);
    }

    public function testAGroupWithAnEditedFirstBlockWritesWithoutThePlaceOfThatBlock(): void
    {
        $parsed = Carve::parseWithLayout("lead\n\n:: t\n: d\n\n\\---->\n\nlast\n");
        $children = array_slice($parsed->tree->children, 1);
        $children[0] = Carve::parse(":: new\n: d\n")->children[0];
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout);

        self::assertStringStartsWith(":: new\n: d\n", $written->source);
    }

    #[DataProvider('positions')]
    public function testARenumberedLayoutKeepsItsSpans(bool $positions): void
    {
        $note = str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout(self::NOTE . "\n" . $note . "\nlast\n", null, $positions);
        $nodes = [];
        foreach ($parsed->layout->nodes as $node) {
            if (preg_match('~^/children/([12])(.*)$~', $node->path, $match) === 1) {
                $nodes[] = $node->withPath('/children/' . ((int)$match[1] - 1) . $match[2]);
            }
        }
        $tree = $parsed->tree->withChildren([$parsed->tree->children[1]]);
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout->withNodes($nodes));

        self::assertSame([], $written->diagnostics);
        self::assertSame($note, $written->source);
    }

    public function testASiblingWithoutALayoutSpanDoesNotStopTheMatch(): void
    {
        $notes = str_replace("\n{*", "\n {*", self::NOTE) . "\n" . self::NOTE;
        $parsed = Carve::parseWithLayout("lead\n\n" . $notes . "\nlast\n");
        $nodes = array_map(
            static fn (LayoutNode $node): LayoutNode => $node->path === '/children/3' ? $node->withByteRange(null, null) : $node,
            $parsed->layout->nodes,
        );
        $children = array_slice($parsed->tree->children, 1);
        $children[1] = $children[1]->withPos(null);
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout->withNodes($nodes));

        self::assertSame([], $written->diagnostics);
        self::assertSame($notes . "\nlast\n", $written->source);
    }

    /**
     * carve-php#7690: the first equal block has another neighbor.
     */
    #[DataProvider('positions')]
    public function testAGroupTakesTheEqualBlocksThatAreNeighbors(bool $positions): void
    {
        $list = ":: t\n: d\n\n";
        $parsed = Carve::parseWithLayout("{$list}removed\n\n{$list}\\---->\n", null, $positions);
        $tree = $parsed->tree->withChildren(array_slice($parsed->tree->children, -2));
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame("{$list}\\---->\n", $written->source);
    }

    /**
     * carve-php#7690: the position of the edited note names its own source, its path that of the note before it.
     */
    public function testAnEditedBlockBehindAMovedOneKeepsItsOwnSpelling(): void
    {
        $indented = str_replace("\n{*", "\n {*", self::NOTE);
        $parsed = Carve::parseWithLayout("lead\n\n" . $indented . "\n" . self::NOTE);
        $children = array_slice($parsed->tree->children, 1);
        self::assertInstanceOf(Footnote::class, $children[1]);
        $children[1] = $children[1]->withKey('c');
        $written = Carve::writeWithDiagnostics($parsed->tree->withChildren($children), null, $parsed->layout);

        self::assertSame([], $written->diagnostics);
        self::assertSame($indented . "\n" . str_replace('[^a]', '[^c]', self::NOTE), $written->source);
    }

    /**
     * carve-php#7690: the layout names no block behind the tree, but the position of the note is not that of its path.
     */
    public function testARemovedBlockIsSeenWithoutAnEntryOfTheLastOne(): void
    {
        $parsed = Carve::parseWithLayout("lead\n\n" . self::NOTE);
        $nodes = array_values(array_filter(
            $parsed->layout->nodes,
            static fn (LayoutNode $node): bool => !str_starts_with($node->path, '/children/1'),
        ));
        $tree = $parsed->tree->withChildren(array_slice($parsed->tree->children, 1));
        $written = Carve::writeWithDiagnostics($tree, null, $parsed->layout->withNodes($nodes));

        self::assertSame([], $written->diagnostics);
        self::assertSame(self::NOTE, $written->source);
    }
}
