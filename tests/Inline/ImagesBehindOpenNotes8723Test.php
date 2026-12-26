<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074 with C2-I-089: images over several lines form behind any number of notes that never close (carve#8723).
 */
final class ImagesBehindOpenNotes8723Test extends TestCase
{
    /**
     * @var string
     */
    private const TEXT_NOTE = "![a %% ]\nx %% [^\n![b %% [[]](u)\n^[[^`]]`\n";

    /**
     * @var string
     */
    private const OPEN_NOTE = "^[![a %% ]\nx %% [^\n![b %% [[]](u)\n";

    #[TestWith([1])]
    #[TestWith([15])]
    #[TestWith([35])]
    #[TestWith([60])]
    #[TestWith([100])]
    public function testEachImageForms(int $groups): void
    {
        $image = "<img src=\"u\" alt=\"a %% ]\nx %% [^\n![b %% [[]\">";
        $textNote = "{$image}\n^[[^<code>]]</code>";

        self::assertSame(
            '<p>' . implode("\n", array_fill(0, $groups, $textNote)) . '</p>',
            Carve::render(str_repeat(self::TEXT_NOTE, $groups)),
        );
        self::assertSame(
            '<p>' . implode("\n", array_fill(0, $groups, "^[{$image}")) . '</p>',
            Carve::render(str_repeat(self::OPEN_NOTE, $groups)),
        );
    }

    /**
     * A closing bracket at the end closes a note over all that follows it, and then no image forms.
     */
    public function testANoteThatClosesAfterAllHoldsNoImage(): void
    {
        $html = Carve::render(str_repeat(self::OPEN_NOTE, 15) . "]\n");

        self::assertStringNotContainsString('<img', $html);
    }

    /**
     * The `%%` in the labels of the later lines stay alt text where an earlier read already tells of their notes.
     */
    public function testImagesFormBehindNotesInFrontOfOpenDelimiters(): void
    {
        $html = Carve::render(str_repeat(self::OPEN_NOTE, 21) . "](u)\n" . str_repeat("![^[ %% ]\n![[^x][[ %% ]](u)]*x\n", 9));

        self::assertSame(10, substr_count($html, '<img '));
    }

    public function testABracketThatClosedNothingBeforeMayCloseANote(): void
    {
        $html = Carve::render(str_repeat("x ![ %% ]\ny ]\n", 40) . "^[![[^] %%]\n[^![[ %%]](u)\n");

        self::assertStringContainsString('<img src="u" alt="[ %%]">', $html);
    }

    public function testACommentBehindANoteMayCloseIt(): void
    {
        $html = Carve::render(str_repeat("x ![ %% ]\ny ]\n", 40) . "x ^[![[^] %% ]\ny %% [[\nz %% ](u)\nw ](v)\n");

        self::assertStringContainsString('<img src="u"', $html);
        self::assertStringNotContainsString('src="v"', $html);
    }

    public function testAnImageFormsAroundOneThatTheEndOfAPartLeavesOpen(): void
    {
        $front = str_repeat("x ![ %% ]\ny ]\n", 40);
        $html = Carve::render($front . "^[^[x](`) ] ![ %% ]\n![b %% ]\nx z`\nx\n](v)\n");

        self::assertStringContainsString("<img src=\"v\" alt=\" %% ]\n![b %% ]\nx z`\nx\n\"></p>", $html);
    }
}
