<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The table reads of the writer's read layer give the same value for the decoded array and for the readonly node.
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
    public function testArrayAndReadonlyFormsAgree(string $source): void
    {
        $document = Carve::parse($source);
        $array = (new ReadonlyInput(kinds: true))->tree($document);

        $this->assertGreaterThan(3, $this->compare(new NodeRead(), $array, $document));
    }

    public function testImportedSpanCounts(): void
    {
        $document = Carve::importDocument('<table><tr><td colspan="2" rowspan="2">a</td><td>b</td></tr></table>')->tree;
        $array = (new ReadonlyInput(kinds: true))->tree($document);

        $this->assertGreaterThan(3, $this->compare(new NodeRead(), $array, $document));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<mixed> $array
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function compare(NodeRead $read, array $array, Node $node): int
    {
        $this->assertSame($read->kind($node), $read->kind($array));
        $this->assertSame($read->header($node), $read->header($array));
        $this->assertSame($read->span($node), $read->span($array));
        $this->assertSame($read->colspan($node), $read->colspan($array));
        $this->assertSame($read->rowspan($node), $read->rowspan($array));
        $this->assertSame($read->align($node), $read->align($array));
        $this->assertSame($read->valign($node), $read->valign($array));
        $this->assertSame($read->width($node), $read->width($array));
        $this->assertSame($read->rowHeadColumns($node), $read->rowHeadColumns($array));
        $this->assertSame($read->keyValues($node), $read->keyValues($array));
        $this->assertSame($read->fieldNames($node), $read->fieldNames($array));
        $count = 1;
        $columns = $read->columns($array);
        foreach ($read->columns($node) as $at => $column) {
            $this->assertIsArray($columns[$at] ?? null);
            $this->assertInstanceOf(Node::class, $column);
            $count += $this->compare($read, $columns[$at], $column);
        }
        $children = $read->childList($array);
        foreach ($read->childList($node) as $at => $child) {
            $arrayChild = $children[$at] ?? null;
            $this->assertIsArray($arrayChild);
            $this->assertInstanceOf(Node::class, $child);
            $count += $this->compare($read, $arrayChild, $child);
        }

        return $count;
    }
}
