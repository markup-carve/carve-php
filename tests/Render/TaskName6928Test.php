<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Descendant and Unicode fallback names from C2-H-174.
 */
final class TaskName6928Test extends TestCase
{
    public function testCaptionOfDirectImageParagraphNamesTask(): void
    {
        $html = Carve::render("- [ ] ![](a.png)\n  ^ Caption text");

        self::assertStringContainsString('disabled aria-label="Caption text"', $html);
    }

    public function testNonBreakingSpaceUsesDefaultName(): void
    {
        $html = Carve::render("- [ ] \u{00A0}");

        self::assertStringContainsString('disabled aria-label="Task"', $html);
    }

    public function testWhitespaceOnlyLocalizedNameUsesEnglishDefault(): void
    {
        $html = Carve::render('- [x] %% hidden', ...Opts::render(['labels' => ['task' => "\u{00A0}"]]));

        self::assertStringContainsString('checked disabled aria-label="Task"', $html);
    }
}
