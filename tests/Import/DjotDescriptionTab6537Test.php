<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotDescriptionTab6537Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function examples(): array
    {
        return [
            'one term' => [":\tt\n\n  d\n", ":: t\n: d\n"],
            'two terms' => [":\tt\n\n  d\n\n:\tu\n\n  e\n", ":: t\n: d\n:: u\n: e\n"],
            'quote' => ["> :\tt\n>\n>   d\n", "> :: t\n> : d\n"],
            'list item' => ["- x\n\n  :\tt\n\n    d\n", "- x\n\n  :: t\n  : d\n"],
            'lazy term continuation' => [":\tt\nd\n", ":: t\n   d\n: %%\n"],
            'tab after an earlier lazy term' => [": a\nfoo\n:\tu\n", ":: a\n   foo\n: %%\n:: u\n: %%\n"],
            'closed marker before paragraph' => [": [r]: /x\n    deep\nfoo\n", ":: %%\n: %%\n\nfoo\n"],
            'bare marker with lazy term' => [": a\nfoo\n:\n  a\nx\n", ":: a\n   foo\n: %%\n:: a\n   x\n: %%\n"],
            'tabbed description with lazy text' => [":\tt\n\n  d\nx\n", ":: t\n: d\n  x\n"],
            'tabbed nested list' => [":\t- x\n", ":: %%\n: - x\n"],
            'tabbed heading' => [":\t# h\n", ":: %%\n: = h\n"],
            'spaced nested list' => [": - x\n", ":: %%\n: - x\n"],
            'empty tabbed marker ends before paragraph' => [":\t\nfoo\n", ":: %%\n: %%\n\nfoo\n"],
            'tabbed heading takes lazy line' => [":\t# h\nfoo\n", ":: %%\n: = h\n    foo\n"],
            'indented term text takes lazy line' => [":\ta\n  # h\nbar\n", ":: a\n   # h\n   bar\n: %%\n"],
            'attribute before tabbed term line' => [": {.x}\n\tfoo\n", ":: foo\n: %%\n"],
            'tab-indented term after empty marker' => [":\t\n\tfoo\n", ":: foo\n: %%\n"],
            'tab-indented fence body' => [":\t```\n\tfoo\n", ":: %%\n: ```\n  foo\n  ```\n"],
            'reference-looking term with trailing space' => [":\t[r]: /x \n", ":: [r]: /x\n: %%\n"],
        ];
    }

    #[DataProvider('examples')]
    public function testTabAfterDescriptionMarker(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testTabRawFenceStopsAtContainerBoundary(): void
    {
        $space = "- [ ] : ```=html\n      a\n  tail\n";
        $tab = "- [ ] :\t```=html\n      a\n  tail\n";
        self::assertSame(
            Carve::importDocument($space, ...Opts::import(['from' => 'djot']))->source,
            Carve::importDocument($tab, ...Opts::import(['from' => 'djot']))->source,
        );
    }
}
