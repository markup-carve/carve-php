<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Layout;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The typed parse builds the layout record from readonly nodes; it must equal the record of the engine tree.
 */
final class TypedLayoutTest extends TestCase
{
    /**
     * One input per fact the parser records, and shapes that rebuild a node after it closes.
     *
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'quote fenced false' => ["> a\n"],
            'fenced quote' => ["::: quote\na\n:::\n"],
            'captioned quote keeps its fact' => ["> a\n^ b\n"],
            'captioned table keeps its format' => ["| a |\n^ cap\n"],
            'pipe table' => ['|  |'],
            'reference link raw' => ["[a][b]\n\n[b]: /u\n"],
            'reference image raw' => ["![a][b]\n\n[b]: /u\n"],
            'joined row and wraps' => ["| |\n+ b |\n"],
            'joined cell spanning columns' => ["| a | b |\n+ c  d |\n"],
            'csv header rows' => ["{table header-rows=3}\n```csv\na\nb\n```\n"],
            'tsv' => ["```tsv\na\tb\n```\n"],
            'bare ordered marker' => ["A.  x\n"],
            'hard break opener' => ["::: \\\na\n:::"],
            'lazy line comment' => ["- ::: |\n  a\n%% c\nb"],
            'include option spelling' => ['{{ a.crv @shift:1 }}'],
            'list continuation styles' => ["- a\nb\n\n- c\n  d\n"],
            'nested quotes and code' => ["> > ```\n> > x\n> > ```\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testTypedLayoutEqualsTheEngineLayout(string $source): void
    {
        $engine = EngineOracleFixture::load('TypedLayoutTest/parses')[$source];
        $typed = Carve::parseWithLayout($source);

        $this->assertSame($engine['layout'], $typed->layout->jsonSerialize());
        $this->assertSame($engine['tree'], TypedTree::json($typed->tree));
        $this->assertSame($engine['diagnostics'], json_decode(json_encode($typed->diagnostics, JSON_THROW_ON_ERROR), true));
    }

    public function testATreeWithoutPositionsTakesTheEnginePath(): void
    {
        $typed = Carve::parseWithLayout("> a\n", positions: false);

        $this->assertSame(EngineOracleFixture::load('TypedLayoutTest/layouts')["> a\n"], $typed->layout->jsonSerialize());
        $this->assertNull($typed->tree->children[0]->pos);
    }
}
