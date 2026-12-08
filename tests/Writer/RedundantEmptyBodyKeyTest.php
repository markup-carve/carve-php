<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-066 and C2-W-136: a mixed head already has a count, so its header footer needs no empty body key.
 */
final class RedundantEmptyBodyKeyTest extends TestCase
{
    public function testImportedMixedHeadAndHeaderFooterNeedNoEmptyBodyKey(): void
    {
        $html = '<table><thead><tr><th scope="col">h</th><td>d</td></tr></thead>'
            . '<tfoot><tr><th colspan="2" scope="row">h</th></tr></tfoot></table>';
        $expected = "{header-rows=1 footer-rows=1}\n|= h | d |\n|= h | < |\n";

        $result = Carve::importDocument($html);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($expected, Carve::format($expected));
    }
}
