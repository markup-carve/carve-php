<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\TestCase;

final class InlineBoundary7479Test extends TestCase
{
    public function testUnderlineCloserStaysOutsideTheName(): void
    {
        foreach (['#t', '@team', '#a.b', '@a-b'] as $name) {
            foreach (['\\-', '\\.', '.\\-', '-\\-', '-\\.'] as $tail) {
                $this->assertCanonical('{_' . $name . $tail . '_}');
            }
        }
    }

    public function testLiteralHyphenAfterRegroupedDashes(): void
    {
        $this->assertCanonical('{/#tag --------\\-/} q');
        $this->assertCanonical('> {*x -----------\\-*} q');
        $this->assertCanonical('x --------------\\-');
    }

    public function testDashRepairsPreserveAdjacentTextAndNames(): void
    {
        $this->assertCanonical('{_#t-\\-._}');
        $this->assertCanonical('/x --------\\- @t/ q');
        $this->assertCanonical('x ----------\\-\\-');
        $this->assertCanonical('x --------\\- #t-');
        $this->assertCanonical('/x --------------\\- --------\\-/');
    }

    public function testDashRunBeforeAnEllipsis(): void
    {
        $this->assertCanonical('/x --------\\-.../');
    }

    public function testOnlyCommentsBetweenDelimiters(): void
    {
        $this->assertCanonical('/{% tail %}/');
        $this->assertCanonical('*{% t %}*');
        $this->assertCanonical('- /{% a %}{% b %}/');
        $this->assertCanonical('word{*{% t %}*}');
        $this->assertCanonical('x{% t %}{/{% t %}/}');
        $this->assertCanonical('{*{% t %}*}{% t %}x');
    }

    private function assertCanonical(string $line): void
    {
        $source = $line . "\n";
        WrittenAs::assert($source, Carve::write(Carve::parse($source)));
        self::assertSame($source, Carve::format($source));
    }
}
