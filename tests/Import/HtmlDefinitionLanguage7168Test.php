<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Test\Support\RoundTrip;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlDefinitionLanguage7168Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function languages(): array
    {
        return [
            'authored key' => ["[x][r]\n\n{.c lang=de}\n[r]: /d\n"],
            'language part' => ["[x][r]\n\n{.c :de}\n[r]: /d\n"],
            'first use overrides key' => ["[x][r]{:fr} and [y][r]\n\n{.c lang=de}\n[r]: /d\n"],
            'key shadowed by distinct language' => ["[x][r]{:de} and [y][r]\n\n{.c lang=de :fr}\n[r]: /d\n"],
            'key shadowed beside own override' => ["[x][r]{:es} and [y][r]\n\n{.c lang=de :fr}\n[r]: /d\n"],
        ];
    }

    #[DataProvider('languages')]
    public function testDefinitionLanguageCarrierKeepsKeyAndFieldDistinct(string $source): void
    {
        if (!HtmlParser::html5()) {
            $this->markTestSkipped('The gate reads with Dom\\HTMLDocument (PHP 8.4)');
        }
        [$verdict, $expected, $got] = RoundTrip::check($source);

        $this->assertSame('equal', $verdict);
        $this->assertSame($expected, $got);
    }
}
