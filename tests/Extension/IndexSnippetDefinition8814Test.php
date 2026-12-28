<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * carve#8814: a snippet definition renders nothing (C2-N-090), so its index terms count where a use copies them.
 */
final class IndexSnippetDefinition8814Test extends TestCase
{
    /**
     * @var string
     */
    private const INDEX = "::: index\n:::\n";

    public function testATermHasOneLinkToTheUseOfItsSnippet(): void
    {
        self::assertSame(
            "<p>x <span id=\"idx-k1-1\" class=\"index-term\"></span></p>\n<div class=\"index\">\n  <ul class=\"index\">\n"
                . "    <li>k1 <a href=\"#idx-k1-1\" class=\"index-backref\" aria-label=\"Back to k1\">↩</a></li>\n  </ul>\n</div>",
            $this->html('{$s}: x :index[k1]' . "\n\n" . '{{ $s }}' . "\n\n" . self::INDEX),
        );
    }

    public function testATermOfAnUnusedSnippetHasNoEntry(): void
    {
        self::assertSame($this->html(self::INDEX), $this->html('{$s}: x :index[k1]' . "\n\n" . self::INDEX));
        self::assertSame(['idx-k2-1'], $this->links('{$s}: :index[k1]' . "\n\n:index[k2]\n\n" . self::INDEX));
    }

    public function testATermCountsOnceForEachUse(): void
    {
        $source = '{$s}: :index[k]' . "\n\n" . '{$t}: a {{ $s }} b {{ $s }}' . "\n\n" . '{{ $t }}' . "\n\n:index[k]\n\n" . self::INDEX;

        self::assertSame(['idx-k-1', 'idx-k-2', 'idx-k-3'], $this->links($source));
    }

    public function testManyUnusedSnippetsKeepTheOutputWithinTheBudget(): void
    {
        $unused = '';
        for ($at = 0; $at < 2000; $at++) {
            $unused .= '{$s' . $at . '}: :index[u' . $at . "]\n\n";
        }
        $source = $unused . ':index[' . str_repeat('a', 30000) . "]\n\n" . str_repeat(self::INDEX . "\n", 200);

        self::assertLessThan(1400000, strlen($this->html($source)));
    }

    private function html(string $source): string
    {
        $index = IndexTerms::bundle();

        return Carve::renderWithDocumentTransforms($source, $index->transforms(), new Options(extensions: [$index]))->html;
    }

    /**
     * @return list<string>
     */
    private function links(string $source): array
    {
        preg_match_all('/href="#(idx-[^"]*)"/', $this->html($source), $found);

        return $found[1];
    }
}
