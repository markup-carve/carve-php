<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A heading that holds only empty math is reported as an empty heading is. The outputs are those of carve-js.
 */
final class DjotEmptyMathHeading7806Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function inputs(): array
    {
        return [
            'inline math' => ["# \$``\n", "\n", ['structure-unspellable']],
            'display math' => ["# \$\$``\n", "\n", ['structure-unspellable']],
            'empty span before the math' => ["# []{}\$``\n", "\n", ['structure-unspellable']],
            'authored id' => ["{#x}\n# \$``\n", "\n", ['structure-unspellable']],
            'text after the heading' => ["## \$``\n\ntext\n", "text\n", ['structure-unspellable']],
            'math with content' => ["# \$`x`\n", "= \$`x`\n", []],
        ];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('inputs')]
    public function testKeepsAHeadingOfEmptyMathInTheTree(string $input, string $expected, array $codes): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        $this->assertSame($expected, $result->source);
        $this->assertSame($codes, array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
    }
}
