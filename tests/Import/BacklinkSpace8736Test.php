<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-063: a backlink is dropped with the spaces before it, also in front of text (carve#8736).
 */
final class BacklinkSpace8736Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function inputs(): array
    {
        return [
            'in the note' => [
                '<section class=footnotes><ol><li id=x>a <a data-footnote-backref></a>b</ol></section>',
                "[^x]: ab\n",
            ],
            'in a paragraph' => [
                '<section class=footnotes><ol><li id=x><p>a <a data-footnote-backref></a>b</p></ol></section>',
                "[^x]: ab\n",
            ],
            'two backlinks' => [
                '<section class=footnotes><ol><li id=x>a <a data-footnote-backref></a> <a data-footnote-backref></a>b</ol></section>',
                "[^x]: ab\n",
            ],
            'a space behind it' => [
                '<section class=footnotes><ol><li id=x>a <a data-footnote-backref></a> b</ol></section>',
                "[^x]: a b\n",
            ],
            'in code' => [
                '<section class=footnotes><ol><li id=x><code>a <a data-footnote-backref>r</a>b</code></ol></section>',
                "[^x]: `a rb`\n",
            ],
            'at the end' => [
                '<section class=footnotes><ol><li id=x><p>a <a data-footnote-backref></a></p></ol></section>',
                "[^x]: a\n",
            ],
        ];
    }

    #[DataProvider('inputs')]
    public function testTheSpacesGoWithTheBacklink(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'html']))->source);
    }
}
