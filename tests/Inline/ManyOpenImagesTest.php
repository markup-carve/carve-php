<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074: an image in a note reads the same behind any number of images that stay open (carve#8710).
 */
final class ManyOpenImagesTest extends TestCase
{
    /**
     * @return array<int, array{int, int}>
     */
    public static function imageCounts(): array
    {
        // C2-I-118: each repetition leaves one image open, and the last bracket of one more finds no room.
        return [1 => [1, 1], 50 => [50, 50], 150 => [150, 150], 197 => [197, 197], 198 => [198, 197]];
    }

    #[DataProvider('imageCounts')]
    public function testEachNoteHoldsItsImageBehindOpenImages(int $count, int $notes): void
    {
        $html = Carve::render(str_repeat("![^[ %% ]\n![[^x][[ %% ]](u)]\n", $count));

        $this->assertSame($notes, substr_count($html, 'role="doc-noteref"'));
        $this->assertSame($notes, substr_count($html, '<img src="u" alt="[^x][[ %% ]">'));
        for ($number = 1; $number <= $notes; $number++) {
            $mark = '![<a id="fnref' . $number . '" href="#fn' . $number . '" role="doc-noteref"><sup>' . $number . '</sup></a>';
            $this->assertStringContainsString($mark, $html);
        }
    }

    /**
     * With more room than the scan that read the rest, the extension opens and its closer takes no link tail.
     */
    public function testAScanThatFoundNoRoomTellsNothingWhereThereIsMore(): void
    {
        $line = 'x ' . str_repeat('[', 195) . "![ %% [\n![x %% [\n[ :n[x](]]](u))\n";
        $alone = trim(Carve::render($line));

        $html = trim(Carve::render(str_repeat("x ![ %% ]\ny ]\n", 40) . $line));

        $this->assertStringEndsWith(substr($alone, strlen('<p>')), $html);
    }

    public function testEachImageKeepsItsAltTextBehindOpenBrackets(): void
    {
        $html = Carve::render(str_repeat("![^[ %% ]\n![[^x][[ %% ]](u)]\n", 150) . "![a %% b](v)\n");

        $this->assertStringContainsString('<img src="v" alt="a %% b">', $html);
    }
}
