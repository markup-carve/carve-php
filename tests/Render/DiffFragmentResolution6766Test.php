<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\TestCase;

final class DiffFragmentResolution6766Test extends TestCase
{
    public function testSecondNoteKeepsItsWholeViewNumberInChangedFragment(): void
    {
        $before = "One[^a] and two[^b].\n\nOld text[^b] here.\n\n[^a]: Note A.\n\n[^b]: Note B.\n";
        $after = str_replace('Old', 'New', $before);

        $html = $this->engineDiff($before, $after);

        self::assertSame(Carve::renderDiff(Carve::parse($before), Carve::parse($after)), $html);
        self::assertStringContainsString('href="#fn2" role="doc-noteref"><sup>2</sup>', $html);
    }

    public function testSecondCaptionKeepsItsWholeViewNumberInChangedFragment(): void
    {
        $first = "{#sun}\n![Sun](sun.png)\n^ Figure #: Sun\n\n";
        $second = "{#moon}\n![Moon](moon.png)\n^ Figure #: Old\n";
        $before = $first . $second;
        $after = $first . str_replace('Old', 'Moon', $second);

        $html = $this->engineDiff($before, $after);

        self::assertSame(Carve::renderDiff(Carve::parse($before), Carve::parse($after)), $html);
        self::assertStringContainsString('Figure 2:', $html);
    }

    public function testRowSpanIsResolvedInItsWholeTableGroup(): void
    {
        $before = "|{rowspan=2} Old | y |\n| ^ | z |\n";
        $after = str_replace('Old', 'New', $before);

        $html = $this->engineDiff($before, $after);

        self::assertSame(Carve::renderDiff(Carve::parse($before), Carve::parse($after)), $html);
        self::assertStringContainsString(
            '<tr><td rowspan="2"><del class="carve-diff">Old</del><ins class="carve-diff">New</ins></td><td>y</td></tr>',
            $html,
        );
    }

    private function engineDiff(string $before, string $after): string
    {
        return Engine::renderDiff(TypedSources::input(Carve::parse($before)), TypedSources::input(Carve::parse($after)));
    }
}
