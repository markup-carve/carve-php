<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use PHPUnit\Framework\TestCase;

final class DjotWordRunReviewTest extends TestCase
{
    public function testUnrelatedLinkDoesNotExtendWord(): void
    {
        $input = 'x]yz{.c} [a](b)';
        $expected = "x][yz]{.c} [a](b)\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Djot))->source);
    }

    public function testEmptyGroupEndsPreviousWord(): void
    {
        $input = 'abc{}def{.c}';
        $expected = "abc[def]{.c}\n";
        self::assertSame($expected, Carve::importDocument($input, host: new PhpImport(from: ImportFormat::Djot))->source);
    }

    public function testRawMarkerStaysOutsideFollowingWordAttribute(): void
    {
        $host = new PhpImport(from: ImportFormat::Djot);
        self::assertSame("[{=html}]{.c}\n", Carve::importDocument("{=html}{.c}\n", host: $host)->source);
        self::assertSame("{=html}[x]{.c}\n", Carve::importDocument("{=html}x{.c}\n", host: $host)->source);
    }
}
