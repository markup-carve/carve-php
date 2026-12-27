<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An angle autolink with a denied scheme keeps its text and is reported (C2-M-051). The outputs are those of carve-js.
 */
final class MarkdownDeniedAutolink7806Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function inputs(): array
    {
        return [
            'beside an allowed one' => ["<javascript:x> <https://a.b>\n", "javascript:x <https://a.b>\n", ['import-destination-denied']],
            'scheme in mixed case' => ["<JavaScript:alert(1)>\n", "JavaScript:alert(1)\n", ['import-destination-denied']],
            'data' => ["<data:text/html,x>\n", "data:text/html,x\n", ['import-destination-denied']],
            'file' => ["<file:///x>\n", "file:///x\n", ['import-destination-denied']],
            'in strong text' => ["**<vbscript:x>**\n", "*vbscript:x*\n", ['import-destination-denied']],
            'address' => ["<a@b.c>\n", "<a@b.c>\n", []],
            'mailto' => ["<mailto:a@b.c>\n", "<mailto:a@b.c>\n", []],
        ];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('inputs')]
    public function testKeepsTheTextOfADeniedAutolink(string $input, string $expected, array $codes): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));
            $this->assertSame($expected, $result->source);
            $found = array_map(static fn ($d): string => $d->code->value, $result->diagnostics);
            // GFM adds a `markdown-*` assessment for each construct.
            $this->assertSame($codes, array_values(preg_grep('/\Amarkdown-/', $found, PREG_GREP_INVERT)));
        }
    }
}
