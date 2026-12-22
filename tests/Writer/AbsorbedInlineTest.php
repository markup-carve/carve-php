<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\TestCase;

final class AbsorbedInlineTest extends TestCase
{
    private function writeTerm(string $prefix): WriteResult
    {
        $tree = Carve::decodeTree(<<<JSON
        {"type":"document","astVersion":"3.0","children":[
          {"type":"definition_list","children":[
            {"type":"definition_term","children":[
              $prefix,
              {"type":"link","key":"r","namespace":"link","refForm":"shortcut",
               "children":[{"type":"text","value":"[r]"}],"href":"https://r"}
            ]},
            {"type":"definition_description","children":[{"type":"paragraph","children":[{"type":"text","value":"d"}]}]}
          ]},
          {"type":"link_reference_definition","key":"r","namespace":"link","href":"https://r"}
        ]}
        JSON);

        return Carve::writeWithDiagnostics($tree);
    }

    public function testIntactTextBeforeLostShortcut(): void
    {
        $result = $this->writeTerm('{"type":"text","value":"a "}');
        self::assertSame(":: a [[r\\]]\n: d\n\n[r]: https://r\n", $result->source);
        self::assertSame(['structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/children/1', $result->diagnostics[0]->path);
    }

    public function testCoalescedTextBeforeLostShortcut(): void
    {
        $result = $this->writeTerm('{"type":"text","value":"a"},{"type":"text","value":" "}');
        self::assertSame(['structure-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/children/2', $result->diagnostics[0]->path);
    }

    public function testLostTextAttributesStillReported(): void
    {
        $result = $this->writeTerm('{"type":"text","value":"a ","attrs":{"classes":["x"]}}');
        self::assertSame('/children/0/children/0/children/0/attrs', $result->diagnostics[0]->path);
    }
}
