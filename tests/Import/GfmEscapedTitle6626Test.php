<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmEscapedTitle6626Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'ticket reproduction' => ["[t]: /u \"C:\\dir\\\"\n\n[t]\n", "\\[t]: \\/u \\\"C:\\dir\\\"\n\n[t]\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testRefusedTitleEscapesDefinitionBracket(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame($expected, Carve::format($expected));
    }

    public function testValidTitlesAndNestedTextKeepTheirExistingSpelling(): void
    {
        self::assertSame("> [x]: \\/u \"title\"\n", Carve::format("> \\[x]: /u \"title\"\n"));
        self::assertSame("\\[x]: \\/u \"title\"\n", Carve::format("\\[x]: /u \"title\"\n"));
        self::assertSame("[z] [x]: \\/u \\\"title\"\n", Carve::format("[z] [x]: /u \\\"title\"\n"));
        self::assertSame("[x]:/u \\\"title\"\n", Carve::format("[x]:/u \\\"title\"\n"));
        self::assertSame("[x]:\t\\/u \\\"title\"\n", Carve::format("[x]:\t/u \\\"title\"\n"));
    }
}
