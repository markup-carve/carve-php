<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.17 unresolved-footnote-keeps-attribute-run.
 */
final class UnresolvedFootnoteTextPortTest extends TestCase
{
    public function testUnresolvedFootnoteAttributesStayVisibleInTextTargets(): void
    {
        $tree = Carve::parse('x[^n]{.c}');

        self::assertSame("x[^n]{.c}\n", Carve::writeTo('plain', $tree));
        self::assertSame("x[^n]{.c}\n", Carve::writeTo('ansi', $tree));
    }
}
