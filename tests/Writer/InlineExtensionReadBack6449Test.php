<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class InlineExtensionReadBack6449Test extends TestCase
{
    public function testLabelTickAndFollowingTextTickReadBack(): void
    {
        $source = "x :a[\\`]\\`\n";
        $tree = TreeEncoder::decodedForWriter(Engine::parse($source));
        $written = Writer::writeWithDiagnostics($tree);

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
        self::assertTrue(TreeEquality::equal($tree, TreeEncoder::decodedForWriter(Engine::parse($written->source))));
    }
}
