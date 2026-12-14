<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * A later double run can be escaped without losing the link before it (C2-W-088).
 */
final class CodeAcrossCloser7749Test extends TestCase
{
    public function testLaterDoubleRunDoesNotLoseEarlierLink(): void
    {
        $source = '[\\`a]()a``b`';
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));
        $result = Carve::writeWithDiagnostics($tree);

        self::assertSame([], $result->diagnostics);
        self::assertSame('[\\`a]()a\\`\\`b\\`' . "\n", $result->source);
    }
}
