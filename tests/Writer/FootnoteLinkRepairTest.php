<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

final class FootnoteLinkRepairTest extends TestCase
{
    public function testWholeTrialKeepsPriorKindEscapesInsideAFootnote(): void
    {
        $source = "[^n]: {\n`a`{l}[[`]\n- * ]()```[```";
        // C2-W-088 Stage B (carve#7872): no candidate reads back, so the group keeps its authored source.
        $expected = $source . "\n";

        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
        $tree = EngineOracleFixture::load('FootnoteLinkRepairTest/trees')[$source];
        $read = (new ReadonlyInput())->tree(Carve::parse($result->source, null, false));
        $this->assertTrue(TreeEquality::equal($tree, $read));
    }
}
