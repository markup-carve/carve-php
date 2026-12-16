<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DelimitedTablePrefixTest extends TestCase
{
    public function testEmptyRecordsDropOnlyTheContainerPadding(): void
    {
        foreach (['csv', 'tsv'] as $format) {
            foreach ([['> ', '> '], ['- ', '  '], ['> - ', '>   ']] as [$first, $prefix]) {
                $blank = rtrim($prefix);
                $source = $first . "{table}\n" . $prefix . "```$format\n"
                    . $prefix . "a\n" . $blank . "\n" . $prefix . "b\n" . $prefix . "```\n";
                self::assertSame($source, Carve::format($source));
            }
        }
    }

    public function testBlankLineInsideAFieldKeepsItsNeighborsPadding(): void
    {
        $source = "> {table}\n> ```csv\n> h\n> \" one\n>\n> two \"\n> ```\n";
        self::assertSame($source, Carve::format($source));
    }
}
