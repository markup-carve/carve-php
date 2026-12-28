<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-133 (carve#7184): each line of a repeating chain asks for escapes of its brackets and the `/` of
 * `/u`. The Stage B escape procedure (carve#6579) places them in bulk per reported kind; lines are carve-js output.
 */
final class EscapeChainProgressionTest extends TestCase
{
    public function testRepeatingChainTakesItsEscapesInBulk(): void
    {
        foreach ([60, 200] as $lines) {
            $result = Carve::importDocument(
                str_repeat('[', 400) . str_repeat("[a *[a][]*[x]: /u\n", $lines),
                ...Opts::import(['from' => 'markdown']),
            );
            self::assertSame([], $result->diagnostics);
            $written = explode("\n", $result->source);
            self::assertSame(array_fill(0, $lines - 1, '\[a /\[a\]\[\]/\[x\]\: \/u'), array_slice($written, 1, $lines - 1));
        }
    }
}
