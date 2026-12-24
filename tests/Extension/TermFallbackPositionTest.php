<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-158: a node of a parsed tree that is one slice of the source carries `pos`.
 */
final class TermFallbackPositionTest extends TestCase
{
    public function testTheSpanOfAnExtensionInATermHasTheRangeOfTheExtension(): void
    {
        $tree = Carve::encodeTree(Carve::parse(':term[a :x[c]]', new Options(extensions: [Glossary::bundle()])));

        self::assertStringContainsString(
            '"pos":{"endColumn":14,"endLine":1,"endOffset":13,"startColumn":9,"startLine":1,"startOffset":8},"type":"span"',
            $tree,
        );
    }
}
