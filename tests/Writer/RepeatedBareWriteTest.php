<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bare write of a supplied tree is left out only where it would repeat the first write (C2-W-010, C2-W-088).
 */
final class RepeatedBareWriteTest extends TestCase
{
    #[DataProvider('sources')]
    public function testWritesSuppliedTree(string $source, string $expected): void
    {
        $this->assertSame($expected, Carve::write(Carve::parse($source)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'pairs of bare marks' => ["a _b_ *c*\n\nd _e_\n", "a \\_b_ *c*\n\nd \\_e_\n"],
            'pair mark and link tail' => ["a _b_ [c](/u)\\(d)\n", "a \\_b_ [c](/u)(d)\n"],
            'literal backslash and cell pipe' => ["a \\\\* _b_\n\n| c \\| d |\n", "a \\\\* \\_b_\n\n| c \\| d |\n"],
            'escape the bare form does without' => ["a \\# b \\[c\\] _d_\n", "a # b [c] \\_d_\n"],
        ];
    }

    #[DataProvider('imports')]
    public function testImportsHeadingLookingText(string $from, string $source): void
    {
        $this->assertSame("\\= Carve 0.2: tooling\n", Carve::importDocument($source, ...Opts::import(['from' => $from]))->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function imports(): array
    {
        return [
            'html' => ['html', '<p>= Carve 0.2: tooling</p>'],
            'gfm' => ['gfm', "= Carve 0.2: tooling\n"],
        ];
    }
}
