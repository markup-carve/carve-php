<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\TestCase;

/**
 * A caller may rewrite `type` on a parsed engine tree before handing it back; the engine reads the new kind.
 */
final class EditedTreeKindTest extends TestCase
{
    public function testRenderResolvesTheRewrittenKind(): void
    {
        $tree = Engine::parse("First.\n\nSecond.\n");
        $first = self::first($tree);
        $first->type = 'heading';
        $first->f['level'] = 1;

        self::assertStringStartsWith("<section id=\"First\">\n  <h1>First.</h1>", Engine::render($tree));
    }

    public function testIncludeDependenciesReadTheRewrittenKind(): void
    {
        $tree = Engine::parse("First.\n");
        $first = self::first($tree);
        $first->type = 'include';
        $first->f['path'] = 'part.crv';

        self::assertSame('part.crv', Engine::includeDependencies($tree)[0]['path'] ?? null);
    }

    public function testTableGridReadsTheRewrittenKind(): void
    {
        $table = self::first(Engine::parse("| a |\n"));
        self::assertSame(NodeType::Table, $table->kind);
        $table->type = 'paragraph';

        $this->expectExceptionMessage('tableGrid: not a table node but paragraph');
        Engine::tableGrid($table);
    }

    private static function first(Node $doc): Node
    {
        $first = $doc->children[0] ?? null;
        self::assertInstanceOf(Node::class, $first);

        return $first;
    }
}
