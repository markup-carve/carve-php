<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\NodeReads;
use MarkupCarve\Carve\Writer\NodeRead;
use PHPUnit\Framework\TestCase;

/**
 * The planner's reads of readonly nodes give what the writer's former decoded array read, over every clause case input
 * (#6658).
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

    public function testSampleReadsAsTheFormerArrayForm(): void
    {
        $this->assertSame(NodeReads::recorded('plan'), NodeReads::plan(new NodeRead(), Carve::parse(self::SOURCE)));
    }

    public function testClauseCasesReadAsTheFormerArrayForm(): void
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/clause-cases.json'), true, 4096);
        $recorded = NodeReads::recorded('planCases');
        $this->assertIsArray($data);
        $this->assertIsArray($recorded);
        $documents = 0;
        foreach (is_array($data['cases'] ?? null) ? $data['cases'] : [] as $case) {
            if (is_array($case) && is_string($case['input'] ?? null) && is_string($case['id'] ?? null)) {
                $reads = NodeReads::plan(new NodeRead(), Carve::parse($case['input']));
                $this->assertSame($recorded[$case['id']] ?? null, md5((string)json_encode($reads)), $case['id']);
                $documents++;
            }
        }
        $this->assertGreaterThan(1000, $documents);
    }

    public function testNodesInKeepsPositionsAndDropsOthers(): void
    {
        $text = new Text('a');
        $this->assertSame([0 => $text, 2 => $text], (new NodeRead())->nodesIn([$text, 'x', $text, 'k' => $text]));
    }
}
