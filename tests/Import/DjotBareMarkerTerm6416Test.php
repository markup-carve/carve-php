<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6416: a bare Djot `:` marker opens the item's blocks; as in djot.js, the first paragraph is the term.
 */
final class DjotBareMarkerTerm6416Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'paragraph after a blank line' => [":\n\n  x\n", ":: x\n: %%\n"],
            'second paragraph is the description' => [":\n\n  x\n\n  y\n", ":: x\n: y\n"],
            'paragraph on the next line' => [":\n  x\n", ":: x\n: %%\n"],
            'attributed paragraph' => [": \n  {.c}\n  x\n", ":: x\n: %%\n"],
            'list on the next line' => [":\n  - a\n: b\n", ":: %%\n: - a\n:: b\n: %%\n"],
            'quote on the next line' => [":\n  > q\n: b\n", ":: %%\n: > q\n:: b\n: %%\n"],
            'code block on the next line' => [":\n  ```\n  c\n  ```\n", ":: %%\n: ```\n  c\n  ```\n"],
            'heading after a blank line' => [":\n\n  # h\n", ":: %%\n: = h\n"],
            'quote' => ["> :\n>\n>   x\n", "> :: x\n> : %%\n"],
            'list item' => ["- :\n\n    x\n  : b\n", "- :: x\n  : %%\n  :: b\n  : %%\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testTerm(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        $this->assertSame($expected, $result->source);
        $this->assertSame([], $result->diagnostics);
    }
}
