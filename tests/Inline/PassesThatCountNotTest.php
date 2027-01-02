<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074 with C2-I-089: what a pass kept counts only where the pass belongs to the reading of the whole content. The
 * expected results are those of the rule applied word for word.
 */
final class PassesThatCountNotTest extends TestCase
{
    /**
     * In each of them a code span holds the first `%%` behind the last note in every pass that reads by the right notes.
     */
    #[TestWith(["^[^[^[](`)]![^[`]\n]`^[[^[``] %%``] %%]`]", '^[[^[<code>] %%</code>]'])]
    #[TestWith(["^[^[^[](`)]![^[`]\n]`^[[^``] %%``] %%]`]", '^[[^<code>] %%</code>]'])]
    #[TestWith(["^[^[](`)[[^[`]\n]`^[[^[``] %%``] %%]`]", '^[[^[<code>] %%</code>]'])]
    #[TestWith(["^[^[^[](`)]^[`]\n]`^[[^[``] %%``] %%]`]", '^[[^[<code>] %%</code>]'])]
    // Here only a walk inside the note shows the `%%` outside the code span.
    #[TestWith(["^^[^[](`)]![^]\n^[[^[``] %%``] %%]`]", '^[[^[<code>] %%</code>]'])]
    #[TestWith(["^[^[](`)]![^[`]\n]`[^^[``] %%``] %%]`]", '[^^[<code>] %%</code>]'])]
    public function testACodeSpanKeepsItsPercent(string $end, string $expected): void
    {
        $html = Carve::render(self::front() . $end . "\n");

        self::assertStringContainsString($expected, $html);
    }

    /**
     * A later comment uncovers an earlier one, and a note of an earlier part closes for a while.
     */
    #[TestWith(["^[![ %%[]\n%%]][`^[[ %%\n] %%]()"])]
    #[TestWith(["^[[^![ %%]\n%%[^]()\n%%[][\n%%[^]"])]
    public function testCommentsSettledOutOfOrderFormNoImage(string $end): void
    {
        self::assertStringNotContainsString('<img ', Carve::render(self::front() . $end . "\n"));
    }

    /**
     * While the first note is open, the `%%` on the third line stands outside every code span. No read but one that knows
     * nothing of that note shows it, and only once the `%%` in front is a comment.
     */
    public function testAPercentThatOnlyASkippedPassShowsIsSettledInItsTurn(): void
    {
        $html = Carve::render(self::front() . "^[[^]\n[![^[[^[][[``] %%`[[\n[]] %%[`[\n``] %%]()[[\n]]\n");

        self::assertSame(1, substr_count($html, '<img '));
    }

    public function testAPercentBetweenTwoThatOneReadWouldSettleIsReadInItsTurn(): void
    {
        $fronts = [
            '',
            str_repeat("x %%\n` %%`\n", 4),
            str_repeat("x %%\n` %%`\n", 10),
            str_repeat('a', 2200) . str_repeat("x %% ]\n", 4),
        ];
        foreach ($fronts as $case => $inFront) {
            $html = Carve::render(self::front() . "![^[{$inFront} %%\n^[[^]\n[![^[[^[][[``]] %%[[\n``] %%]()");

            self::assertSame(1, substr_count($html, '<img '), "case {$case}");
        }
    }

    public function testRunsThatEndEarlyTakeNoReadsFromAnImageInFront(): void
    {
        $source = str_replace("]]\n", "x ![a %% [\ny %% ](u)\n]]\n", self::front()) . '![^[' . str_repeat('a', 2200)
            . str_repeat("x %% ]\n", 4) . str_repeat("x %%\n` %%`\n", 4) . " %%\n^[]";

        self::assertSame(1, substr_count(Carve::render($source), '<img '));
    }

    public function testPercentSignsInManyCodeSpansUseUpNoReads(): void
    {
        $source = str_repeat("^[![a %% ]\nx %% [^\n![b %% [[]](u)\n", 35)
            . '^[![' . str_repeat("x %%\n` %%`\n", 10) . str_repeat('a', 2200) . ']';

        self::assertSame(35, substr_count(Carve::render($source), '<img '));
    }

    public function testManyHiddenPercentSignsAreNotEachReadForOnTheirOwn(): void
    {
        $seconds = static function (int $count): float {
            $source = self::front() . "^[[^]\n[![^[[^[][[``] %%`[[\n" . str_repeat("x %%\n", $count) . "[]] %%[`[\n``] %%]()[[\n]]\n";
            $start = hrtime(true);
            Carve::render($source);

            return (hrtime(true) - $start) / 1e9;
        };
        $seconds(50);

        // A read for each of them took 14 seconds.
        self::assertLessThan(5.0, $seconds(800));
    }

    public function testManyPercentSignsInAnImageHideNoOther(): void
    {
        $open = "^[![a %% ]\nx %% [^\n![b %% [[]](u)\n";
        $source = str_repeat($open, 35) . '![a `' . str_repeat(' %%', 16_385) . '`](v)';

        self::assertSame(36, substr_count(Carve::render($source), '<img '));
    }

    public function testPercentSignsInALongCodeSpanTakeLittleMemory(): void
    {
        $source = self::front() . '`' . str_repeat(' %%', 300_000) . '`]';
        memory_reset_peak_usage();
        $before = memory_get_usage();
        Carve::render($source);

        self::assertLessThan(40_000_000, memory_get_peak_usage() - $before);
    }

    /**
     * Text so long and with so many comments that the first reading would have to guess.
     */
    private static function front(): string
    {
        return str_repeat('x ', 1050) . "^[x ^[a]\n![q %% ]\n" . str_repeat("x %% ]\n", 30) . "]]\n";
    }
}
