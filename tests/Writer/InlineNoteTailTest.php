<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class InlineNoteTailTest extends TestCase
{
    public function testTheInnerPairDoesNotTakeTheNoteCloser(): void
    {
        foreach (['[\\|]', '[[\\|]]', '[a *b* \\|]', '[\\|] `[`', '[\\|] [a](u)'] as $content) {
            $input = '^[' . $content . ']()';
            $expected = str_replace('\\|', '|', $input) . "\n";
            self::assertSame($expected, Carve::format($input));
            self::assertSame($expected, Carve::write(Carve::parse($input)));
            self::assertSame($expected, Carve::format($expected));
        }
    }

    public function testUnmatchedOpenerStillNeedsTheTailEscape(): void
    {
        self::assertSame("^[\\[]\\(z)\n", Carve::format('^[\\[](z)'));
    }
}
