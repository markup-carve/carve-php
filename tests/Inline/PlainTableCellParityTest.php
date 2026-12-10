<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class PlainTableCellParityTest extends TestCase
{
    public function testSingleAndMixedInlineCellsKeepTheirHtmlAndPositions(): void
    {
        $source = "|= Form |= Value |\n"
            . "| Strong | *bold words* |\n"
            . "| Emphasis | /soft words/ |\n"
            . "| Code | `a<b` |\n"
            . "| Mixed | a *bold* |\n";
        $expected = <<<'HTML'
<table>
  <thead>
    <tr><th scope="col">Form</th><th scope="col">Value</th></tr>
  </thead>
  <tbody>
    <tr><td>Strong</td><td><strong>bold words</strong></td></tr>
    <tr><td>Emphasis</td><td><em>soft words</em></td></tr>
    <tr><td>Code</td><td><code>a&lt;b</code></td></tr>
    <tr><td>Mixed</td><td>a <strong>bold</strong></td></tr>
  </tbody>
</table>
HTML;
        self::assertSame($expected, Carve::render(Opts::doc($source)));

        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        $rows = $tree['children'][0]['children'][1]['children'] ?? [];
        foreach (['strong', 'emphasis', 'code'] as $index => $type) {
            $child = $rows[$index]['children'][1]['children'][0]['children'][0] ?? null;
            self::assertIsArray($child);
            self::assertSame($type, $child['type']);
            self::assertSame(strpos($source, ['*bold words*', '/soft words/', '`a<b`'][$index]), $child['pos']['startOffset']);
        }
        self::assertSame('text', $rows[3]['children'][1]['children'][0]['children'][0]['type'] ?? null);
    }
}
