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
    #[TestWith([34])]
    #[TestWith([35])]
    #[TestWith([93])]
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
     * Each group leaves an entry open, so behind the depth limit (C2-I-118) no more images form.
     */
    #[TestWith([self::TEXT_NOTE, 250, 199])]
    #[TestWith([self::OPEN_NOTE, 209, 198])]
    #[TestWith([self::OPEN_NOTE, 250, 198])]
    #[TestWith(["![^[ %% ]\n![[^x][[ %% ]](u)]\n", 221, 197])]
    public function testImagesFormUpToTheDepthLimit(string $group, int $groups, int $images): void
    {
        self::assertSame($images, substr_count(Carve::render(str_repeat($group, $groups)), '<img '));
    }

    /**
     * The `%%` in front of the last image is a comment, or that would be a second image in the last group.
     */
    #[TestWith([1])]
    #[TestWith([34])]
    #[TestWith([93])]
    public function testNoImageFormsTooMany(int $groups): void
    {
        $html = Carve::render(str_repeat("^[a ![b{*% %% ]% ]\n[^x](u)![a %% b](v)\n", $groups));

        self::assertSame($groups, substr_count($html, '<img '));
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

    public function testClosersThatEndEveryNoteLeaveNoImage(): void
    {
        $html = Carve::render(str_repeat(self::OPEN_NOTE, 40) . 'x ' . str_repeat('a] ', 120) . "\n");

        self::assertStringNotContainsString('<img', $html);
    }

    /**
     * The scan of the part in front already reads into the note `^[![`.
     */
    public function testANoteDirectlyBehindAPartHoldsItsImage(): void
    {
        $html = Carve::render(str_repeat(self::TEXT_NOTE, 36) . "^[[^](^[![[^x][[ %%]]()][ %%]\n");

        self::assertSame(37, substr_count($html, '<img '));
        self::assertStringContainsString('<img src="" alt="[^x][[ %%]">', $html);
    }

    /**
     * A `%%` that is settled far ahead does not void what later reads record in front of it.
     */
    public function testAPercentSettledFarAheadKeepsLaterRecords(): void
    {
        $group = "![^[ *}/[[]\n![[^x][[ %% ]](u)]*x\n![^[ %% ]\n![[^x][[ %% ]](u)]\n/ ](u)\n";
        $html = Carve::render(str_repeat(self::TEXT_NOTE, 36) . str_repeat($group, 14));

        self::assertSame(50, substr_count($html, '<img '));
    }

    /**
     * A destination holds no opener behind a link or an image, but its brackets count behind a note (C2-I-066, C2-I-089). So
     * an earlier read does not tell of the brackets behind it where the closer may end another entry now.
     */
    #[TestWith([self::TEXT_NOTE, 20, 9, 20])]
    #[TestWith([self::TEXT_NOTE, 40, 9, 40])]
    #[TestWith([self::OPEN_NOTE, 20, 9, 20])]
    #[TestWith([self::OPEN_NOTE, 40, 9, 40])]
    #[TestWith(["![^[ %% ]\n![[^x][[ %% ]](u)]*x\n", 36, 9, 36])]
    public function testADestinationWithAnOpenerFormsNoImageTooMany(string $front, int $groups, int $behind, int $images): void
    {
        $group = "y^[![^[![ %%]\n%%[^](^[)\n^[[]\n%%[^[]]]\n";
        $html = Carve::render(str_repeat($front, $groups) . str_repeat($group, $behind));

        self::assertSame($images, substr_count($html, '<img '));
    }

    /**
     * The first `%%` is text where the open note reads its caret pair as a bracket, and hidden in a code span once the note
     * is text. It stands in no image there, so it is a comment in front of the second one (C2-I-074, C2-I-089).
     */
    #[TestWith([self::TEXT_NOTE, 20])]
    #[TestWith([self::TEXT_NOTE, 36])]
    #[TestWith([self::OPEN_NOTE, 40])]
    public function testAPercentThatACodeSpanHidesIsAComment(string $front, int $groups): void
    {
        $html = Carve::render(str_repeat($front, $groups) . "x^[![[^[[`]`] %%]` %%[[\n]]()\n");

        self::assertSame($groups, substr_count($html, '<img '));
    }

    /**
     * Brackets in a code span take no memory of their own.
     */
    #[TestWith([']', 200_000])]
    #[TestWith(['[]', 300_000])]
    #[TestWith(['[]]', 300_000])]
    #[TestWith(['``', 300_000, 'a', 'b'])]
    public function testManyBracketsInACodeSpanTakeLittleMemory(string $brackets, int $count, string $front = '', string $end = ''): void
    {
        $source = str_repeat(self::OPEN_NOTE, 40) . 'x `' . $front . str_repeat($brackets, $count) . $end . "`\n";
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $html = Carve::render($source);

        self::assertSame(40, substr_count($html, '<img '));
        self::assertLessThan(32 << 20, memory_get_peak_usage() - $before);
    }
}
