<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\Typed\Diff\DiffLayout;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-021: `renderDiff()` treats the `<div role="heading">` of a heading below level six as a heading.
 */
final class ShiftedHeadingDiff8635Test extends TestCase
{
    /**
     * @return array<string, array{string, string, bool, string}>
     */
    public static function headings(): array
    {
        $raw = ' `<div>r</div>`{=html}';
        $marks = '<del class="carve-diff">Old</del><ins class="carve-diff">New</ins>';

        return [
            // DR-042 of the shared cases (carve-php#7759).
            'a changed heading keeps its element and its section' => [
                "====== Old\n\nbody\n", "====== New\n\nbody\n", true,
                "<section id=\"New\">\n  <div role=\"heading\" aria-level=\"7\">{$marks}</div>\n  <p>body</p>\n</section>",
            ],
            'without sections' => [
                "====== Old\n", "====== New\n", false, "<div role=\"heading\" aria-level=\"7\" id=\"New\">{$marks}</div>",
            ],
            'in a quote' => [
                "> ====== Old\n", "> ====== New\n", true,
                "<blockquote>\n  <div role=\"heading\" aria-level=\"7\" id=\"New\">{$marks}</div>\n</blockquote>",
            ],
            'with a raw div in the heading' => [
                "====== Old{$raw}\n", "====== New{$raw}\n", false,
                "<div role=\"heading\" aria-level=\"7\" id=\"New\">{$marks} <div>r</div></div>",
            ],
            // C2-H-005: a line break inside inline content has no indent (carve#8635).
            'a soft break in an inserted heading' => [
                "p\n", "====== New\n       *b*\n", true,
                "<del class=\"carve-diff\">\n  <p>p</p>\n</del>\n<section id=\"New-b\">\n  <ins class=\"carve-diff\">\n"
                . "    <div role=\"heading\" aria-level=\"7\">New\n<strong>b</strong></div>\n  </ins>\n</section>",
            ],
            'a soft break in a changed heading' => [
                "====== Old\n       *b*\n", "====== New\n       *b*\n", true,
                "<section id=\"New-b\">\n  <div role=\"heading\" aria-level=\"7\">{$marks}\n<strong>b</strong></div>\n</section>",
            ],
        ];
    }

    #[DataProvider('headings')]
    public function testAHeadingBelowLevelSix(string $before, string $after, bool $sections, string $html): void
    {
        $options = Opts::of(['headingShift' => 1, 'rawHtml' => true, 'sections' => $sections]);

        self::assertSame($html, Carve::renderDiff(Carve::parse($before), Carve::parse($after), $options));
    }

    public function testAContainerWithTheHeadingRoleHoldsBlocks(): void
    {
        self::assertSame(
            "  <div role=\"heading\">\n    <p>a</p>\n  </div>",
            (new DiffLayout())->indent("<div role=\"heading\">\n  <p>a</p>\n</div>", 1),
        );
    }
}
