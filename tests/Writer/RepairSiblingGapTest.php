<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-017: a later repaired group uses the sibling gap already written by the document.
 */
final class RepairSiblingGapTest extends TestCase
{
    public function testTheStandaloneGuardDoesNotDoubleTheSiblingGap(): void
    {
        $input = "    [^n]: y\n[^n]: # H\n\n---\n[H][]\n";
        $expected = "[^n]\\: y\n[^n]\\: # H\n\n---\n[H][]\n";

        self::assertSame($expected, Carve::format($input));
        self::assertSame($expected, Carve::format($expected));
    }
}
