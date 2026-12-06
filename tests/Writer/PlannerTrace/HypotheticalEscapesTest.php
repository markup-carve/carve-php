<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\Passes;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\TestCase;

final class HypotheticalEscapesTest extends TestCase
{
    public function testTrialsApplyEscapesBeforeComparingTheirParsedGroups(): void
    {
        $tree = TreeEncoder::decodedForWriter(Engine::parse("{_=\\._} {_b=\\._}\n"));
        $document = Node::mirror($tree);
        $writer = new WriterState(new TreeSpell());
        $writer->groupWriter = new TreeGroupWriter();

        Passes::writeGroup($writer, $document, $document->children(), true);

        self::assertSame('{_\=._} {_b\=._}', implode("\n", $writer->lines));
        self::assertSame([], $writer->lost);
    }
}
