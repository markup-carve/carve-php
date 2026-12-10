<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * A caller may rewrite `type` in a tree before handing it back; the typed reader reads the new kind.
 */
final class EditedTreeKindTest extends TestCase
{
    public function testRenderResolvesTheRewrittenKind(): void
    {
        $tree = self::tree("First.\n\nSecond.\n");
        $tree['children'][0]['type'] = 'heading';
        $tree['children'][0]['level'] = 1;

        self::assertStringStartsWith("<section id=\"First\">\n  <h1>First.</h1>", Carve::render(Opts::doc($tree)));
    }

    public function testIncludeDependenciesReadTheRewrittenKind(): void
    {
        $tree = self::tree("First.\n");
        $tree['children'][0] = ['type' => 'include', 'path' => 'part.crv'];

        self::assertSame('part.crv', Carve::includeDependencies(Opts::doc($tree))[0]->path ?? null);
    }

    public function testTableGridReadsTheRewrittenKind(): void
    {
        $table = Opts::document(self::tree("| a |\n"))->children[0];
        self::assertSame(NodeType::Table, $table->type());
        $tree = self::tree("| a |\n");
        $tree['children'][0] = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'a']]];

        $this->expectExceptionMessage('table: not a table node but paragraph');
        Carve::tableGrid(Opts::document($tree)->children[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source, null, false)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);

        return $tree;
    }
}
