<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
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
}
