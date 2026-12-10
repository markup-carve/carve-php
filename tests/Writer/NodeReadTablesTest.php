<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\NodeReads;
use MarkupCarve\Carve\Writer\NodeRead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The table reads of readonly nodes give what the writer's former decoded array read (#6658).
 */
final class NodeReadTablesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'spans and marks' => ["|= a |= b |= c |\n| x | < | y |\n| ^ | z | w |\n"],
            'aligned columns' => ["{aligns=<,> valigns=^,v widths=10,20.5}\n| a | b |\n|> c |v d |\n"],
            'body keys' => ["{body-rows=1,1 body-header-rows=1,0 body-header-cols=1}\n|= h |\n|= a |\n| b |\n| c |\n"],
            'foot and comment' => ["{footer-rows=1}\n| a |{.r}\n%% note\n| f |\n"],
            'delimited' => ["{table}\n```csv\na,\"b,c\"\nd,e\n```\n"],
            'cell attributes' => ["|{#i .c} a |=~ b |\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testReadsAsTheFormerArrayForm(string $source): void
    {
        $recorded = NodeReads::recorded('tables');
        $reads = NodeReads::tables(new NodeRead(), Carve::parse($source));

        $this->assertSame(is_array($recorded) ? $recorded[$this->dataName()] ?? null : null, $reads);
    }

    public function testImportedSpanCounts(): void
    {
        $document = Carve::importDocument('<table><tr><td colspan="2" rowspan="2">a</td><td>b</td></tr></table>')->tree;

        $this->assertSame(NodeReads::recorded('importedTable'), NodeReads::tables(new NodeRead(), $document));
    }
}
