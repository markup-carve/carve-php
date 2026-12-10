<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #6275: imported text with `+` before a hyphen run reads back as written (C2-I-117, C2-W-099). The expected sources
 * are carve-js main's.
 */
final class PlusHyphenRun6275Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function gfmCases(): array
    {
        return [
            'reproduction' => ["a +--+ b and x+--y\n", "a \\+-\\-\\+ b and x\\+-\\-y\n", '<p>a +--+ b and x+--y</p>'],
            'longer run' => ["x+---y\n", "x\\+-\\--y\n", '<p>x+---y</p>'],
            'strong' => ["**+--**\n", "*\\+-\\-*\n", '<p><strong>+--</strong></p>'],
            'link' => ["[+--](u)\n", "[\\+-\\-](u)\n", '<p><a href="u">+--</a></p>'],
            'heading' => ["# h +-- z\n", "= h \\+-\\- z\n", '<h1>h +-- z</h1>'],
            'table cell' => ["| a |\n|---|\n| x+--y |\n", "|= a |\n| x\\+-\\-y |\n", '<td>x+--y</td>'],
            'plus-minus stays' => ["a +- b\n", "a \\+- b\n", '<p>a +- b</p>'],
            'hyphen before' => ["a -+-- b\n", "a -+-\\- b\n", '<p>a -+-- b</p>'],
        ];
    }

    #[DataProvider('gfmCases')]
    public function testGfmImportReadsBack(string $gfm, string $expected, string $html): void
    {
        $source = Carve::importDocument($gfm, ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame($expected, $source);
        self::assertStringContainsString($html, Carve::render($source));
    }

    public function testHtmlImportReadsBack(): void
    {
        $source = Carve::importDocument('<p>a +--+ b</p>')->source;
        self::assertSame("a \\+-\\-\\+ b\n", $source);
        self::assertSame('<p>a +--+ b</p>', Carve::render($source));
    }

    public function testPlusMinusBeforeInsertCloserReadsBack(): void
    {
        $source = Carve::importDocument('<p><ins>a+-</ins></p>')->source;
        self::assertSame("{+a\\+-+}\n", $source);
        self::assertSame('<p><ins>a+-</ins></p>', Carve::render($source));
    }
}
