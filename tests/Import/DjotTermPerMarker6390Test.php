<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6390: each Djot `:` marker starts its own definition item.
 */
final class DjotTermPerMarker6390Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'two terms' => [": a\n: b\n", ":: a\n: %%\n:: b\n: %%\n"],
            'three terms' => [": a\n: b\n: c\n", ":: a\n: %%\n:: b\n: %%\n:: c\n: %%\n"],
            'quote' => ["> : a\n> : b\n", "> :: a\n> : %%\n> :: b\n> : %%\n"],
            'list item' => ["- : a\n  : b\n", "- :: a\n  : %%\n  :: b\n  : %%\n"],
            'description below the second term' => [": a\n: b\n\n  d\n", ":: a\n: %%\n:: b\n: d\n"],
            'description below the first term' => [": a\n\n  d\n: b\n", ":: a\n: d\n:: b\n: %%\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testTerms(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
