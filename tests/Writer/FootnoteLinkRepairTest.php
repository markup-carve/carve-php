<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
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
        $tree = TreeEncoder::decodedForWriter(Carve::parse($source));
        $read = TreeEncoder::decodedForWriter(Carve::parse($result->source));
        $this->assertTrue(TreeEquality::equal($tree, $read));
    }
}
