<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GfmNumericReferenceBracketTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'loose brackets' => ["[a][1] ] [\n\n[1]: /y\n", "[a][1] ] [\n\n[1]: /y\n"],
            'undefined reference' => ["[x][] [1]\n\n[1]: /y\n", "\\[x]\\[] [1]\n\n[1]: /y\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testANumericLabelBesideTextBracketsImports(string $source, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($source, ...Opts::import(['from' => 'gfm']))->source);
    }
}
