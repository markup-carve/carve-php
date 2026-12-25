<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-089, C2-I-118: how a note reads does not depend on how many notes that never close stand in front of it
 * (carve#8599).
 */
final class NotesAnyNumberTest extends TestCase
{
    /**
     * @var string
     */
    private const PAIR = "^[![^[[^][^] %%]\n![[^] %%](u)\n";

    /**
     * @var string
     */
    private const ALONE = "^[<img src=\"u\" alt=\"^[[^][^] %%]\n![[^] %%\">";

    /**
     * @return array<int, array{int}>
     */
    public static function counts(): array
    {
        return [1 => [1], 99 => [99], 100 => [100], 800 => [800], 3200 => [3200]];
    }

    #[DataProvider('counts')]
    public function testEachPairOfLinesReadsAsAlone(int $count): void
    {
        $html = $this->paragraph(self::ALONE, $count);

        $this->assertSame($html, Carve::render(str_repeat(self::PAIR, $count)));
        $this->assertSame(
            str_replace('%%', 'aa', $html),
            Carve::render(str_replace('%%', 'aa', str_repeat(self::PAIR, $count))),
        );
    }

    /**
     * The code span of the first note hides the `^[` of the second, but not that of the third.
     */
    public function testAnAtomHidesANoteFromTheOneInFront(): void
    {
        $this->assertSame($this->paragraph(':n[^[[^a`]', 99), Carve::render(str_repeat(":n[^[[^a`]\n", 99)));
    }

    /**
     * CC-8872: one entry is left for the last note, so the `[` in it is text and the `]` closes the note.
     */
    public function testANoteWithNoRoomForTheBracketInItCloses(): void
    {
        $html = Carve::render(str_repeat(":n[^[[^a`]\n", 100));

        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
        $this->assertStringContainsString(':n[<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>', $html);
        $this->assertStringContainsString('<p>[^a`<a', $html);
    }

    /**
     * In the note in front, the code span hides the extension, so the shared `]` takes a link tail there.
     */
    public function testAReadingIsNotTakenOverWhereABracketClosesSomethingElse(): void
    {
        $this->assertStringContainsString('x ^[[^`] <a id="fnref1"', Carve::render("x ^[[^`] ^[:n[`](])\n"));
    }

    public function testDelimitersWithoutRoomInTheNoteInFrontCount(): void
    {
        $html = Carve::render('x ' . str_repeat('[', 197) . " ^[[^[] ^[*a[x]\n");

        $this->assertStringContainsString('<p>*a[x<a', $html);
    }

    /**
     * Each pass shows one more note here, and the last note forms in the last pass.
     */
    public function testAReferenceInANoteIsTextWhereThePassesEnd(): void
    {
        $html = Carve::render(str_repeat('^[[^`]]`', 7) . "^[[^c]]`\n\n[^c]: n\n");

        $this->assertStringContainsString('<p>[^c]<a href="#fnref1"', $html);
        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }

    public function testANoteInANoteIsTextWhereThePassesEnd(): void
    {
        foreach ([6, 7] as $count) {
            $html = Carve::render(str_repeat('^[[^`]]`', $count) . "^[a ^[b]]`\n");

            $this->assertSame(1, substr_count($html, 'role="doc-noteref"'), $count . ' notes in front');
            $this->assertStringContainsString('<p>a ^[b]<a href="#fnref1"', $html);
        }
    }

    /**
     * The first note has no room for the extension, so its bracket takes a link tail there but not in the second note.
     */
    public function testAnExtensionThatFindsRoomInALaterNoteClosesTheNote(): void
    {
        $html = Carve::render('x ' . str_repeat('[', 197) . " ^[[^x[] ^[a :n[b](])\n");

        $this->assertSame(1, substr_count($html, 'role="doc-noteref"'));
    }

    private function paragraph(string $line, int $count): string
    {
        return '<p>' . implode("\n", array_fill(0, $count, $line)) . '</p>';
    }
}
