<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * A row that starts another block ends a GFM table (league/commonmark 2.10.10, the composer floor).
 */
final class GfmTableEndsAtBlockStartTest extends TestCase
{
    public function testBlockStartEndsTheTable(): void
    {
        $cases = [
            "| a | b |\n|---|---|\n> quote | text\n" => "|= a |= b |\n\n> quote | text\n",
            "| a | b |\n|---|---|\n- item | text\n" => "|= a |= b |\n\n- item | text\n",
            "| a |\n|---|\n# heading | text\n" => "|= a |\n\n= heading | text\n",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source, $input);
        }
    }
}
