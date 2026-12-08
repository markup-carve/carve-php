<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\BraceBlock;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

/**
 * The planner's reads give the same answer for the writer's decoded array and for the readonly node, over every
 * clause case input, so the writer input can flip to readonly nodes without changing a plan.
 */
final class NodeReadPlanTest extends TestCase
{
    private const SOURCE = <<<'CRV'
        - [ ] task {#i .c k=v}
        - plain

        Some "quotes" -- and --- dashes... ![alt %%x[](u) [ref][] `c`{=html} $x$ $$y$$

        {.a .b #id k="v w"}
        Para with {_under_} and :ext[inner]{.c} and ^[note].

        ::: div {.d}
        text
        :::
        CRV;

    private NodeRead $read;

    private int $nodes = 0;

    protected function setUp(): void
    {
        $this->read = new NodeRead();
    }

    public function testSampleAgrees(): void
    {
        $this->assertSame(1, $this->compareSource(self::SOURCE));
        $this->assertGreaterThan(30, $this->nodes);
    }

    public function testClauseCasesAgree(): void
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/clause-cases.json'), true, 4096);
        $this->assertIsArray($data);
        $documents = 0;
        foreach (is_array($data['cases'] ?? null) ? $data['cases'] : [] as $case) {
            if (is_array($case) && is_string($case['input'] ?? null) && is_string($case['id'] ?? null)) {
                $documents += $this->compareSource($case['input'], $case['id']);
            }
        }
        $this->assertGreaterThan(1000, $documents);
    }

    public function testNodesInKeepsPositionsAndDropsOthers(): void
    {
        $text = ['type' => 'text'];
        $this->assertSame([0 => $text, 2 => $text], $this->read->nodesIn([$text, 'x', $text, 'k' => $text]));
    }

    private function compareSource(string $source, string $label = 'sample'): int
    {
        $document = Carve::parse($source);
        $array = (new ReadonlyInput(kinds: true))->tree($document);
        $this->compare($array, $document, $label);

        return 1;
    }

    /**
     * @param array<string, mixed> $array
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $at
     */
    private function compare(array $array, Node $node, string $at): void
    {
        $this->nodes++;
        $read = $this->read;
        $this->assertSame($read->kind($array), $read->kind($node), $at);
        $this->assertSame($read->glyph($array), $read->glyph($node), $at);
        $this->assertSame($read->smartKind($array), $read->smartKind($node), $at);
        $this->assertSame($read->refForm($array), $read->refForm($node), $at);
        $this->assertSame($read->display($array), $read->display($node), $at);
        $this->assertSame($read->hasTask($array), $read->hasTask($node), $at);
        $this->assertSame($read->hasRole($array), $read->hasRole($node), $at);
        $this->assertSame($read->hasAttrs($array), $read->hasAttrs($node), $at);
        $this->assertSame($read->attrId($array), $read->attrId($node), $at);
        $this->assertSame($read->attrClasses($array), $read->attrClasses($node), $at);
        $this->assertSame($read->attrKeyValues($array), $read->attrKeyValues($node), $at);
        $this->assertSame($read->lang($array), $read->lang($node), $at);
        $this->assertSame(BraceBlock::of($array, [], $read), BraceBlock::of($node, [], $read), $at);
        $this->assertSame(
            BraceBlock::of($array, ['pipes' => true], $read),
            BraceBlock::of($node, ['pipes' => true], $read),
            $at,
        );
        $arrayLists = $read->nodeLists($array);
        $lists = $read->nodeLists($node);
        $this->assertSame(array_keys($arrayLists), array_keys($lists), $at);
        foreach ($lists as $slot => $list) {
            $this->assertSame(array_keys($arrayLists[$slot]), array_keys($list), $at . '/' . $slot);
            foreach ($list as $index => $child) {
                $arrayChild = $arrayLists[$slot][$index];
                $this->assertIsArray($arrayChild, $at);
                $this->assertInstanceOf(Node::class, $child, $at);
                $this->compare($arrayChild, $child, $at . '/' . $slot . '/' . $index);
            }
        }
    }
}
