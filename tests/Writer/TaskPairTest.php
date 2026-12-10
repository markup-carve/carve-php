<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#7442, markup-carve/carve#7464: text behind an escaped task-shaped pair at the start of an item.
 */
final class TaskPairTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function leads(): array
    {
        return [
            'bullet' => ['- '],
            'ordered' => ['. '],
            'quoted' => ['> - '],
            'nested' => ['- - '],
            'nested in a quote' => ['- > - '],
            'second item' => ["- a\n- "],
        ];
    }

    #[DataProvider('leads')]
    public function testEmphasisKeepsTheBareDelimiters(string $lead): void
    {
        $tails = ['/b/ w', '*b* w', '/b/ [z](/u)', '/b/ w \\[c]', '*b* w \\[c]', '/b/ /c/ \\[d]', '/b/ *c* \\[d]', '  /b/ \\[c]'];
        foreach ($tails as $tail) {
            foreach (["\n", "\n\n[y]: /u\n"] as $end) {
                $this->assertWrites("{$lead}\\[x] {$tail}{$end}", "{$lead}\\[x] {$tail}{$end}");
            }
        }
    }

    #[DataProvider('leads')]
    public function testEveryBracketTakesABackslash(string $lead): void
    {
        foreach (['\\[x]', '\\[ ]', '\\[>]', '\\[-]'] as $pair) {
            foreach ([' w [c]', ' [c]', ' [ ] w', ' [c] [d]', ' /[c]/ w', ' [l](/u) [c]'] as $tail) {
                $expected = $lead . $pair . preg_replace('/\[(?!l\])/', '\\[', $tail) . "\n";
                $this->assertWrites($expected, "{$lead}{$pair}{$tail}\n");
                $this->assertWrites($expected, $expected);
            }
        }
    }

    public function testBracketsStayBareBehindABoxOfTheTree(): void
    {
        $this->assertWrites("- [x] [c] w\n", "- [x] [c] w\n");
        $this->assertWrites("- [ ] w [c]\n", "- [ ] w [c]\n");
    }

    /**
     * The import writes the text bare first, so the repair reads the pair as a task box.
     */
    public function testImportsFromGfmWithTheBareDelimiters(): void
    {
        $this->assertSame(
            "- \\[x] /b/ [z](/u)\n",
            Carve::importDocument("- \\[x] *b* [z](/u)\n", ...Opts::import(['from' => 'gfm']))->source,
        );
        $this->assertSame(
            "- \\[x] /b/ w \\[c]\n",
            Carve::importDocument("- \\[x] *b* w [c]\n", ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    private function assertWrites(string $expected, string $source): void
    {
        $this->assertSame($expected, Carve::write(Carve::parse($source)));
    }
}
