<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7851: the info string after a fence's language is reported as `import-attribute-dropped`.
 */
final class FenceMeta7851Test extends TestCase
{
    /**
     * @param string $input
     * @param array<string, mixed> $options
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private static function losses(string $input, array $options): array
    {
        $result = Carve::importDocument($input, ...Opts::import($options));

        return array_values(array_filter(
            $result->diagnostics,
            fn (Diagnostic $entry): bool => $entry->channel === Channel::RenderLoss,
        ));
    }

    public function testReportsTheQuotedTitleWithItsRange(): void
    {
        $input = "```js \"Zq9marker\"\nx\n```\n";
        $this->assertSame("```js\nx\n```\n", Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        $losses = self::losses($input, ['from' => 'gfm']);
        $this->assertCount(1, $losses);
        $this->assertSame('import-attribute-dropped', $losses[0]->code->value);
        $this->assertSame('warning', $losses[0]->severity->value);
        $this->assertSame([6, 17], [$losses[0]->range?->startOffset, $losses[0]->range?->endOffset]);
    }

    public function testStrictLossesMakesItAnError(): void
    {
        $losses = self::losses("```js \"a\"\nx\n```\n", ['from' => 'gfm', 'strictLosses' => true]);
        $this->assertSame(['error'], array_map(fn (Diagnostic $entry): string => $entry->severity->value, $losses));
    }

    public function testAnEntitySeparatorIsReportedWithoutARange(): void
    {
        $losses = self::losses("```js&#32;meta\nx\n```\n", ['from' => 'gfm']);
        $this->assertCount(1, $losses);
        $this->assertSame('import-attribute-dropped', $losses[0]->code->value);
        $this->assertNull($losses[0]->range);
    }

    /**
     * @param string $input
     * @param string $from
     * @param array<array{int, int}> $expected
     */
    #[DataProvider('shapes')]
    public function testRangesCoverTheMetaInEveryHost(string $input, string $from, array $expected): void
    {
        $ranges = [];
        foreach (self::losses($input, ['from' => $from]) as $entry) {
            $this->assertSame('import-attribute-dropped', $entry->code->value, $input);
            $ranges[] = [$entry->range?->startOffset, $entry->range?->endOffset];
        }
        $this->assertSame($expected, $ranges, $input);
    }

    /**
     * @return array<string, array{string, string, array<array{int, int}>}>
     */
    public static function shapes(): array
    {
        return [
            'any words' => ["```js title=x {.k} [g]\nx\n```\n", 'gfm', [[6, 22]]],
            'trailing space' => ["```js \"a\"  \t\nx\n```\n", 'gfm', [[6, 9]]],
            'tilde fence' => ["~~~js \"a\"\nx\n~~~\n", 'gfm', [[6, 9]]],
            'space before the language' => ["```  js   \"a\" \nx\n```\n", 'gfm', [[10, 13]]],
            'CommonMark' => ["```js \"a\"\nx\n```\n", 'markdown', [[6, 9]]],
            'quote, UTF-8 offsets' => ["> ~~~py   ünï \"t\" [g]  \n> x\n> ~~~\n", 'gfm', [[10, 23]]],
            'list item' => ["- a\n\n  ``` rb title=x\n  y\n  ```\n", 'gfm', [[14, 21]]],
            'frontmatter' => ["---\na: 1\n---\n\n```js \"a\"\nx\n```\n", 'gfm', [[20, 23]]],
            'CRLF' => ["p\r\n\r\n```js \"a\"\r\nx\r\n```\r\n", 'gfm', [[11, 14]]],
            'lone CR' => ["p\r\r```js \"a\"\rx\r```\r", 'gfm', [[9, 12]]],
            'lone CR frontmatter' => ["---\ra: 1\r---\r\r```js \"a\"\rx\r```\r", 'gfm', [[20, 23]]],
            'uncalled note' => ["[^1]: n\n    ```py \"in note\"\n    y\n    ```\n", 'gfm', [[18, 27]]],
            'folded abbreviation code span' => ["*[A]: `one\ntwo`\n\n```js title=x\nx\n```\n", 'gfm', [[23, 30]]],
            'unclosed fence' => ["```js \"a\"\nx\n", 'gfm', [[6, 9]]],
            'several fences' => ["```a \"1\"\nx\n```\n\n```b\ny\n```\n\n~~~c \"3\"\nz\n~~~\n", 'gfm', [[5, 8], [33, 36]]],
            'table repair before' => ["[r]: /u\n\n| a\\|b |\n|---|\n\n```js \"a\"\nx\n```\n", 'gfm', [[31, 34]]],
            'footnote' => ["x[^1]\n\n[^1]: note\n\n    ```js \"a\"\n    y\n    ```\n", 'gfm', [[29, 32]]],
            'language only' => ["```js\nx\n```\n", 'gfm', []],
            'language and spaces' => ["```js   \nx\n```\n", 'gfm', []],
            'no info' => ["```\nx\n```\n", 'gfm', []],
            'indented code' => ["    ```js \"a\"\n", 'gfm', []],
            'code span' => ["`` `js \"a\"` ``\n", 'gfm', []],
        ];
    }
}
