<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotUnclosedFenceBlank7444Test extends TestCase
{
    public function testTrailingBlankIsKeptOnlyOnceBeforeSyntheticCloser(): void
    {
        foreach (['- ' => '  ', '> ' => '> '] as $marker => $indent) {
            foreach ([1, 2, 3] as $blanks) {
                $input = $marker . "```\n" . $indent . "x\n" . str_repeat($indent . "\n", $blanks);
                $expected = $marker . "```\n" . $indent . "x\n"
                    . str_repeat($marker === '> ' ? ">\n" : "\n", $blanks - 1) . $indent . "```\n";

                self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
            }
        }
    }

    public function testTopLevelFenceKeepsItsPayloadBlank(): void
    {
        $input = "```\nx\n \n";
        self::assertSame("```\nx\n \n```\n", Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
