<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074: brackets, stars and image openers that stay open in front carry over from part to part, so an image behind
 * any number of comment lines reads as it does behind none (carve#8652, carve#8681).
 */
final class ImagePartsOpenEntriesTest extends TestCase
{
    /**
     * @var string
     */
    private const FRONT = "x ![ %% ]\ny ]\n";

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function fronts(): iterable
    {
        foreach (['a [ b', 'a *b', 'x ![', 'a {*b', 'a :n[ b'] as $line) {
            foreach ([0, 6, 36, 37, 300, 3000] as $count) {
                yield "`{$line}` and {$count} pairs" => [$line, $count];
            }
        }
    }

    #[DataProvider('fronts')]
    public function testTheImageFormsBehindAnEntryThatStaysOpen(string $line, int $count): void
    {
        $html = Carve::render($line . "\n" . str_repeat(self::FRONT, $count) . "x ![a %% [\ny %% ](u)\n");

        $this->assertStringEndsWith("x <img src=\"u\" alt=\"a %% [\ny %% \"></p>", $html);
        $this->assertSame($count, substr_count($html, "x ![\ny ]\n"));
    }

    /**
     * carve#8681, shape 2: the image that opens on the changed line closes at the last `](u)`.
     */
    #[DataProvider('pairsBehind')]
    public function testAnOpenerStaysOpenOverManyLines(int $count): void
    {
        $behind = str_repeat(self::FRONT, $count);
        $html = Carve::render(str_repeat(self::FRONT, 40) . "x ![ %% ]![y ]\n" . $behind . "x ![a %% ]\ny %% ]\n](u)\n");

        $this->assertSame(
            '<p>' . str_repeat("x ![\ny ]\n", 40) . "x <img src=\"u\" alt=\" %% ]![y ]\n" . $behind . "x ![a %% ]\ny %% ]\n\"></p>",
            $html,
        );
    }

    /**
     * @return array<int, array{int}>
     */
    public static function pairsBehind(): array
    {
        return [0 => [0], 10 => [10], 49 => [49], 100 => [100], 1000 => [1000]];
    }

    public function testTheOpenImageTakesWhatStandsBehindTheComments(): void
    {
        $front = str_repeat(self::FRONT, 300);

        $this->assertSame(
            "<p>x <img src=\"u\" alt=\"\n{$front}*a* {*b*} \"> c</p>",
            Carve::render("x ![\n{$front}*a* {*b*} ](u) c\n"),
        );
    }

    public function testAnOpenImageMayCoverThePercentSignInTheLabelOfAnother(): void
    {
        $this->assertSame(
            '<p>' . str_repeat("x ![\ny ]\n", 40) . 'x <img src="u" alt=" ![a][k %% ] b "></p>',
            Carve::render(str_repeat(self::FRONT, 40) . "x ![ ![a][k %% ] b ](u)\n"),
        );
    }

    /**
     * The text of a pair may be far longer than the key it folds to (C2-I-079), and an escaped pipe of a cell is one byte
     * of it (C2-B-224).
     */
    public function testALongPairStillNamesAShortKey(): void
    {
        $blanks = str_repeat(' ', 500);

        $this->assertStringContainsString('<a href="u">', Carve::render("[a{$blanks}b]\n\n[a b]: u\n"));
        $pipes = str_repeat('\\|', 60);
        $this->assertStringContainsString('<a href="u">', Carve::render("|= [{$pipes}] |\n\n[" . str_repeat('|', 60) . "]: u\n"));
        $this->assertStringNotContainsString('<a', Carve::render('[' . str_repeat('ab ', 500) . "]\n\n[a b]: u\n"));
    }
}
