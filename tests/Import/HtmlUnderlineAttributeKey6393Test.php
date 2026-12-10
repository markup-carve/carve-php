<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6393: C2-W-125 case nine escapes the `=` of an underline whose braced spelling reads as an attribute block,
 * also in the importer's write.
 */
final class HtmlUnderlineAttributeKey6393Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'equals dot' => ['<p><u>=.</u></p>', "{_\\=._}\n"],
            'equals letter' => ['<p><u>=a</u></p>', "{_\\=a_}\n"],
            'lone equals' => ['<p><u>=</u></p>', "{_\\=_}\n"],
            'key before equals' => ['<p><u>a=.</u></p>', "{_a\\=._}\n"],
            'hyphenated key' => ['<p><u>a-b=c</u></p>', "{_a-b\\=c_}\n"],
            'between text' => ['<p>x<u>=.</u>y</p>', "x{_\\=._}y\n"],
            'spaced equals stays bare' => ['<p><u>= .</u></p>', "{_= ._}\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testEscape(string $html, string $expected): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }
}
