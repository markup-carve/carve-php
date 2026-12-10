<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Snippet\Expander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7990 (C2-H-201, C2-H-165): a profile-degraded resolved cross-reference draws on the derived-text budget
 * where its text is written, and past it writes its key. The expected outputs are carve-js main's.
 */
final class ProfileXrefBudget7990Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Option\RenderProfile, 2: int, 3: string, 4: int}>
     */
    public static function cases(): array
    {
        return [
            'comment' => ['</#h> </#h> </#h>', RenderProfile::Comment, 3, '<p>ABC h h</p>', 1],
            'minimal' => ['</#h> </#h> </#h>', RenderProfile::Minimal, 3, '<p>ABC h h</p>', 1],
            'block degraded as a whole' => ['| </#h> | </#h> |', RenderProfile::Comment, 3, '<p>ABC | h</p>', 1],
            'link written as text' => ['[</#h> </#h>](javascript:x)', RenderProfile::Comment, 3, '<p>ABC h</p>', 1],
            'link written as text first' => ['[</#h>](javascript:x) </#h>', RenderProfile::Comment, 3, '<p>ABC h</p>', 1],
            'text-only link inside a link' => [
                '[a [</#h>](javascript:y) b](/u) </#h>',
                RenderProfile::Comment,
                3,
                '<p><a href="/u" rel="nofollow ugc">a ABC b</a> h</p>',
                1,
            ],
            'note not written' => ["a[^n] </#h>\n\n[^n]: </#h>", RenderProfile::Comment, 3, '<p>a[^n] ABC</p>', 0],
            'table caption' => ["| a |\n^ </#h> </#h>", RenderProfile::Comment, 3, "<p>a</p>\n<p>ABC h</p>", 1],
            'div title' => ["::: note \"</#h> </#h>\"\nb\n:::", RenderProfile::Comment, 3, '<p>ABC h b</p>', 1],
            'snippet document' => ['{$v}: X' . "\n\n" . '</#h> </#h> {{ $v }}', RenderProfile::Comment, 3, '<p>ABC h {{ $v }}</p>', 1],
            'snippet document caption' => ['{$v}: X' . "\n\n| a |\n^ </#h>", RenderProfile::Comment, 100, "<p>a</p>\n<p>ABC</p>", 0],
            // The engine path measures whether a nested paragraph writes text before it writes it; the measure charges nothing.
            'snippet document list item' => [
                '{$v}: X' . "\n\n- </#h> </#h>",
                RenderProfile::Comment,
                3,
                "<ul>\n  <li>ABC h</li>\n</ul>",
                1,
            ],
            'snippet document quote' => [
                '{$v}: X' . "\n\n> </#h> </#h>",
                RenderProfile::Comment,
                3,
                '<blockquote><p>ABC h</p></blockquote>',
                1,
            ],
            'within the budget' => ['</#h> </#h>', RenderProfile::Comment, 6, '<p>ABC ABC</p>', 0],
        ];
    }

    #[DataProvider('cases')]
    public function testDegradedCrossReferenceDrawsOnTheBudget(
        string $body,
        RenderProfile $profile,
        int $limit,
        string $html,
        int $reports,
    ): void {
        Expander::$testLimits = ['derivedTextBytes' => $limit];
        try {
            $result = Carve::renderWithDiagnostics("{#h}\n= ABC\n\n" . $body . "\n", new Options(profile: $profile));
        } finally {
            Expander::$testLimits = null;
        }

        $this->assertSame("<p># ABC</p>\n" . $html, $result->html);
        $codes = array_map(static fn (Diagnostic $entry): string => $entry->code, $result->diagnostics);
        $this->assertCount($reports, array_keys($codes, 'derived-text-budget', true));
    }

    public function testDiffComparesDegradedBlocksWithoutChargingThemAgain(): void
    {
        $before = Carve::parse("{#h}\n= ABC\n\nx\n");
        $after = Carve::parse("{#h}\n= ABC\n\n| a |\n^ </#h> </#h>\n");
        Expander::$testLimits = ['derivedTextBytes' => 6];
        try {
            $html = Carve::renderDiff($before, $after, new Options(profile: RenderProfile::Comment));
        } finally {
            Expander::$testLimits = null;
        }

        $this->assertSame(
            "<p># ABC</p>\n<p><del class=\"carve-diff\">x</del><ins class=\"carve-diff\">a</ins></p>\n"
            . "<ins class=\"carve-diff\">\n  <p>ABC ABC</p>\n</ins>",
            $html,
        );
    }
}
