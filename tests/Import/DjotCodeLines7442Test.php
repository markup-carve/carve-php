<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotCodeLines7442Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'definition after a star break' => [": t\n  ```\n  ***\nx\n", ":: t\n   `\n   *** x`\n: %%\n"],
            'star break inside a closed span' => ["`a\n***\nb`\n", "`a ***\nb`\n"],
            'table row inside a closed span' => ["`a\n| x |\nb`\n", "`a | x |\nb`\n"],
            'ordinary closed span retains break' => ["a `one\ntwo` z\n", "a `one\ntwo` z\n"],
            'ordinary unclosed span retains break' => ["a `one\ntwo\n", "a `one\ntwo`\n"],
            'terminal marker retains break' => ["`a\n***`\n", "`a\n***`\n"],
            'adjacent star rows join from the end' => ["`a\n***\n***\nb`\n", "`a\n*** ***\nb`\n"],
            'adjacent table rows join both boundaries' => ["`a\n| x |\n| y |\nb`\n", "`a | x | | y |\nb`\n"],
            'star then table joins the shared boundary' => ["`a\n***\n| x |\nb`\n", "`a\n*** | x |\nb`\n"],
            'escaped closing pipe is not a table row' => ["`a\n|x\\|\nb`\n", "`a\n|x\\|\nb`\n"],
            'even backslashes leave a table closing pipe' => ["`a\n|x\\\\|\nb`\n", "`a |x\\\\|\nb`\n"],
            'image alt retains the authored break' => ["![`a\n***\nb`](url)\n", "![a\n\\***\nb](url)\n"],
            'empty last code line joins after star row' => ["`\n***\n`\n", "`\n*** `\n"],
            'empty last code line joins after table row' => ["`\n| x |\n`\n", "`\n| x | `\n"],
            'spaced star row joins after itself' => ["`a\n*** \nb`\n", "`a\n***  b`\n"],
            'spaced table row joins after itself' => ["`a\n| x | \nb`\n", "`a\n| x |  b`\n"],
            'spaced pipe row joins after an escaped pipe' => ["`a\n|x\\| \nb`\n", "`a\n|x\\|  b`\n"],
            'spaced table row before a bare table row joins both sides' => ["`a\n| x | \n| y |\nz`\n", "`a | x |  | y |\nz`\n"],
            'two spaced table rows keep the first boundary' => ["`a\n| x | \n| y | \nz`\n", "`a\n| x |  | y |  z`\n"],
            'star before a spaced and bare table pair' => ["`a\n***\n| x | \n| y |\nb`\n", "`a\n*** | x |  | y |\nb`\n"],
            'spaced table before star and bare table' => ["`a\n| x | \n***\n| y |\nb`\n", "`a | x |  *** | y |\nb`\n"],
            'rejected raw suffix keeps its code break' => ["`a\n***\nb`{=foo_bar}\n", "`a\n***\nb`{=foo_bar}\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testDjotCodeLineBreaks(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
    }
}
