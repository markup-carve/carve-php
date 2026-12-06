<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * cmark-gfm reads a footnote definition as `[^label]:[ \t]*`: the separator is optional and belongs to the marker.
 */
final class GfmFootnoteSeparator6575Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function definitions(): array
    {
        return [
            'one word' => ["see[^n]\n\n[^n]:a\n", "see[^n]\n\n[^n]: a\n"],
            'several words' => ["see[^n]\n\n[^n]:a b c\n", "see[^n]\n\n[^n]: a b c\n"],
            'non-ASCII label' => ["see[^é]\n\n[^é]:ü b\n", "see[^é]\n\n[^é]: ü b\n"],
            'URL' => ["see[^n]\n\n[^n]:http://x.y\n", "see[^n]\n\n[^n]: [http://x.y](http://x.y)\n"],
            'below a paragraph' => ["see[^n]\n[^n]:a\n", "see[^n]\n\n[^n]: a\n"],
            'adjacent notes' => ["see[^n] [^m]\n\n[^n]:a\n[^m]:b\n", "see[^n] [^m]\n\n[^n]: a\n\n[^m]: b\n"],
            'continuation paragraph' => ["see[^n]\n\n[^n]:a\n\n    b\n", "see[^n]\n\n[^n]: a\n\n  b\n"],
            'in a quote' => ["> see[^n]\n>\n> [^n]:a\n", "> see[^n]\n\n[^n]: a\n"],
            'tab' => ["see[^n]\n\n[^n]:\ta\n", "see[^n]\n\n[^n]: a\n"],
            'six spaces open no code block' => ["see[^n]\n\n[^n]:      a\n", "see[^n]\n\n[^n]: a\n"],
        ];
    }

    #[DataProvider('definitions')]
    public function testSeparator(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}
