<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('destinations')]
    public function testADestinationAndATitleCount(string $term): void
    {
        $value = str_repeat('a', 12000);
        $definitions = "\n\n[r]: /@\n\n[t]: /u \"@\"\n\n[d]: /u {title=@}\n\n[i]: /u {#@}\n\n[k]: /u {.@}\n\n[l]: /u {:en}";
        [$bytes, $links] = $this->indexes(str_replace('@', $value, ':index[' . $term . ']' . $definitions));

        self::assertGreaterThan(900000, $bytes);
        self::assertLessThan(1100000, $bytes);
        self::assertLessThan(200, $links);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function destinations(): iterable
    {
        yield 'a link' => ['[a](/@)'];
        yield 'an image' => ['![a](/@)'];
        yield 'a title' => ['[a](/u "@")'];
        yield 'an image title' => ['![a](/u "@")'];
        yield 'an autolink' => ['<https://e.x/@>'];
        yield 'a destination of a definition' => ['[a][r]'];
        yield 'a title of a definition' => ['[a][t]'];
        yield 'an attribute of a definition' => ['[a][d]'];
        yield 'an unresolved cross-reference' => ['</#@>'];
        yield 'an unresolved reference' => ['[a][@]'];
        yield 'an unresolved reference inside link text' => ['[a [b][@]](/u)'];
        yield 'a denied value of an unresolved reference' => ['[a][missing]{title=javascript:@}'];
        yield 'a language over that of a definition' => ['[a][l]{lang=@}'];
        yield 'the id of a definition' => ['[a][i]'];
        yield 'a class of a reference and its definition' => ['[a][k]{.@}'];
        yield 'the label of a collapsed reference' => ['[@][]'];
    }

    #[DataProvider('unwritten')]
    public function testADestinationThatIsNotWrittenDoesNotCount(string $term): void
    {
        [, $links] = $this->indexes(':index[' . str_replace('@', str_repeat('a', 12000), $term) . ']');

        self::assertSame(200, $links);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unwritten(): iterable
    {
        yield 'a pair that a title replaces' => ['[a](/u "t"){title=@}'];
        yield 'a link inside link text' => ['[a [b](/@)](/u)'];
        yield 'a denied destination' => ['[a](javascript:@)'];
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
