<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Node;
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
        self::assertSame($expected, Engine::render($source));

        $table = Engine::parse($source)->children[0] ?? null;
        self::assertInstanceOf(Node::class, $table);
        $body = $table->children[1] ?? null;
        self::assertInstanceOf(Node::class, $body);
        $rows = $body->children ?? [];
        foreach (['strong', 'emphasis', 'code'] as $index => $type) {
            $child = $rows[$index]->children[1]->children[0]->children[0] ?? null;
            self::assertInstanceOf(Node::class, $child);
            self::assertSame($type, $child->type);
            self::assertSame(strpos($source, ['*bold words*', '/soft words/', '`a<b`'][$index]), $child->start);
        }
        self::assertSame('text', $rows[3]->children[1]->children[0]->children[0]->type ?? null);
    }
}
