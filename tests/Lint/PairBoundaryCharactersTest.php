<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class PairBoundaryCharactersTest extends TestCase
{
    public function testSeparatorsAreContentAtPairEdges(): void
    {
        foreach (["\u{0085}", "\u{2028}", "\u{2029}"] as $separator) {
            $source = "**{$separator}**";
            $finding = Carve::lint($source)[0];
            self::assertSame('markdown-strong-double-star', $finding->code->value);
            self::assertSame(strlen($source), $finding->range?->endOffset);
            self::assertSame("\\*\\*{$separator}**\n", Carve::format($source));
        }
        foreach (["\v", "\f", "\u{00A0}"] as $space) {
            self::assertSame([], Carve::lint("**{$space}**"));
        }
    }
}
