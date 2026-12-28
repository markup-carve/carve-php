<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * GFM labels fold lower then upper case, so a dotless i names the label of an i.
 */
final class DotlessLabelTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sources(): array
    {
        return [
            'dotless use' => ["[go][ı]\n\n[i]: /url\n", "[go][i]\n\n[i]: /url\n"],
            'dotless definition' => ["[go][i]\n\n[ı]: /url\n", "[go][ı]\n\n[ı]: /url\n"],
            'table cell' => ["| [ıi] |\n|---|\n\n[iı]: /u\n", "|= [ıi][iı] |\n\n[iı]: /u\n"],
            'the first definition wins' => [
                "[a][ı] [b][i]\n\n[ı]: /1\n[i]: /2\n",
                "[a][ı] [b][ı]\n\n[ı]: /1\n",
            ],
            'abbreviation expansion' => [
                "*[ABC]: [go][ı]\n\nABC\n\n[i]: /url\n",
                "*[ABC]: [go][i]\n\nABC\n\n[i]: /url\n",
            ],
            'note' => ["a[^n]\n\n[^n]: see [go][ı]\n\n[i]: /url\n", "a[^n]\n\n[^n]: see [go][i]\n\n[i]: /url\n"],
            'a dotted capital stays another label' => ["[İ]\n\n[i]: /u\n", "[İ]\n\n[i]: /u\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testLabelIsFound(string $source, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($source, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testLookingForALabelSparesTheExpansionLimit(): void
    {
        $source = "[ı](/inline) [go][i]\n\n[i]: /url \"" . str_repeat('t', 51_000) . "\"\n";

        $this->assertStringStartsWith(
            "[ı](/inline) [go][i]\n",
            Carve::importDocument($source, ...Opts::import(['from' => 'gfm']))->source,
        );
    }
}
