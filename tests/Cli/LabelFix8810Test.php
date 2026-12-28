<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LabelFix8810Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function withheld(): array
    {
        return [
            'definition' => ["See [**Note**].\n\n[**Note**]: /u\n"],
            'closing hashes' => ["# a ##\n\n[a ##][]\n"],
            'used twice' => ["See [**N**] and [**N**].\n\n[**N**]: /u\n"],
            'used three times' => ["[**N**]\n\n[**N**][]\n\n[**N**]\n\n[**N**]: /u\n"],
            'definition first' => ["[**N**]: /u\n\nSee [**N**].\n"],
            'footnote beside it' => ["See [**N**] and [^**N**].\n\n[**N**]: /u\n\n[^**N**]: foot\n"],
            'heading reference' => ["# **N**\n\nSee [x][**N**].\n"],
            'strikethrough' => ["See [~~N~~].\n\n[~~N~~]: /u\n"],
        ];
    }

    #[DataProvider('withheld')]
    public function testAFixThatAddsAFindingIsLeftOut(string $source): void
    {
        $counts = [];
        self::assertSame($source, Fixer::fix($source, [], $counts));
        self::assertSame([], $counts);
        self::assertNotSame([], Carve::lint($source));
    }

    public function testAnotherRuleIsStillFixed(): void
    {
        $counts = [];
        $source = "~~old~~ and [**N**].\n\n[**N**]: /u\n";
        self::assertSame("{~old~} and [**N**].\n\n[**N**]: /u\n", Fixer::fix($source, [], $counts));
        self::assertSame(['markdown-strikethrough-double-tilde' => 1], $counts);
    }

    public function testALabelChangedInEveryPlaceIsFixed(): void
    {
        self::assertSame("# *N*\n\nSee [*N*][].\n", Fixer::fix("# **N**\n\nSee [**N**][].\n", []));
    }

    public function testManyLabelsTakeFewAttempts(): void
    {
        $uses = $definitions = '';
        for ($i = 0; $i < 300; $i++) {
            $uses .= "See [**N{$i}**].\n\n";
            $definitions .= "[**N{$i}**]: /u{$i}\n";
        }
        self::assertSame($uses . $definitions, Fixer::fix($uses . $definitions, []));
    }
}
