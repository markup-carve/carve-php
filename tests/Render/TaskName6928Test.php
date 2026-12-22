<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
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

    /**
     * C2-B-165, C2-H-174 (carve#8450): only a U+FEFF at the start of the source is skipped; elsewhere it is content.
     */
    public function testInteriorByteOrderMarkNamesTask(): void
    {
        foreach (
            [
                "- [ ] \u{FEFF}" => "\u{FEFF}",
                "- [ ] > a\u{FEFF}" => "a\u{FEFF}",
                "- [ ] # \u{FEFF}" => "\u{FEFF}",
                "- [ ] ::: note \"\u{FEFF}t\"\n      :::" => "\u{FEFF}t",
                "- [ ] > \u{2002}" => 'Task',
                "- [ ] \u{85}" => 'Task',
            ] as $source => $name
        ) {
            $expected = 'disabled aria-label="' . $name . '"';
            self::assertStringContainsString($expected, Carve::render($source));
            self::assertStringContainsString($expected, Engine::render($source));
        }
    }
}
