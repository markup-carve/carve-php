<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * The source-backed C2-W-088 fallback remains available after the supplied-tree repair.
 */
final class CodeAcrossCloser7749PerfTest extends TestCase
{
    public function testAuthoredInputKeepsItsSourceWhileTreeWriteIsLossless(): void
    {
        $source = '[\\`a]()a``b`';
        self::assertSame($source . "\n", Carve::format($source));

        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame([], $result->diagnostics);
        self::assertSame('[\\`a]()a\\`\\`b\\`' . "\n", $result->source);
    }

    public function testEditedTreeWithOldLayoutStillRepairs(): void
    {
        $layout = Carve::parseWithLayout('[\\`a]()a``b`')->layout;
        $tree = Carve::parse('[\\`x]()a``b`');
        $result = Carve::writeWithDiagnostics($tree, null, $layout);

        self::assertSame([], $result->diagnostics);
        self::assertSame($result->source, Carve::write($tree, null, $layout));
    }
}
