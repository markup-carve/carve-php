<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\TestCase;

final class FootnoteLinkRepairTest extends TestCase
{
    public function testWholeTrialKeepsPriorKindEscapesInsideAFootnote(): void
    {
        $source = "[^n]: {\n`a`{l}[[`]\n- * ]()```[```";
        $expected = "[^n]: {\n  `a`{l}[[\\`]\n  \\- \\* ]()`[`\n";

        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
        $tree = WriterTree::of(Engine::parse($source));
        $read = WriterTree::of(Engine::parse($result->source));
        $this->assertTrue(TreeEquality::equal($tree, $read));
    }
}
