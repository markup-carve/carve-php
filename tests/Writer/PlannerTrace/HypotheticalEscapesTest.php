<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

final class HypotheticalEscapesTest extends TestCase
{
    public function testTrialsApplyEscapesBeforeComparingTheirParsedGroups(): void
    {
        $tree = (new ReadonlyInput())->tree(Carve::parse("{_=\\._} {_b=\\._}\n", null, false));
        $document = ReadonlyTree::written($tree);
        $writer = new WriterState(new TreeSpell());
        $writer->groupWriter = new TreeGroupWriter();

        $writer->passes()->writeGroup($document, $document->children(), true);

        self::assertSame('{_\=._} {_b\=._}', implode("\n", $writer->lines));
        self::assertSame([], $writer->lost);
    }
}
