<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-052: the budget of the index counts what the writer writes of an entry (markup-carve/carve 8682).
 */
final class IndexBudget8682Test extends TestCase
{
    public function testALanguageCountsInEachSpelling(): void
    {
        $language = str_repeat('a', 12000);
        [$short, $shortLinks] = $this->indexes(':index[[a]{:' . $language . '}]');
        [$pair, $pairLinks] = $this->indexes(':index[[a]{lang=' . $language . '}]');

        self::assertLessThan(1100000, $short);
        self::assertSame($pair, $short);
        self::assertSame($pairLinks, $shortLinks);
        self::assertGreaterThan(0, $shortLinks);
    }

    public function testAPairThatIsNotWrittenDoesNotCount(): void
    {
        [$bytes, $links] = $this->indexes(':index[[a](/u){href=' . str_repeat('a', 12000) . '}]');

        self::assertLessThan(100000, $bytes);
        self::assertSame(200, $links);
    }

    /**
     * @return array{int, int} The bytes of the page and its back-links.
     */
    private function indexes(string $entry): array
    {
        $names = ['carve.index', 'carve.indexTerm'];
        $options = Opts::of(['extensions' => $names, 'renderers' => array_fill_keys($names, 'standard')]);
        $html = Carve::render($entry . "\n\n" . str_repeat("::: index\n:::\n\n", 200), $options);

        return [strlen($html), substr_count($html, 'href="#idx-')];
    }
}
