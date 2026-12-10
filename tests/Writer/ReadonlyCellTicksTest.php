<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\RepairPlanner;
use PHPUnit\Framework\TestCase;

/**
 * The table cell chain takes a readonly cell as it takes the array form (#6658, stage W2f).
 */
final class ReadonlyCellTicksTest extends TestCase
{
    public function testAGluedBacktickBehindCodeIsFoundInBothForms(): void
    {
        $paragraph = self::firstCellParagraph(Carve::parse("| `a`\\`b |\n"));
        $this->assertNotNull($paragraph);
        $read = new NodeRead();

        $fromNode = RepairPlanner::gluedTicks($read, $paragraph);

        $this->assertNotSame([], $fromNode);
        $this->assertSame(self::arrayFormReads('ticks'), $fromNode);
    }

    private static function firstCellParagraph(Node $node): ?CellParagraph
    {
        if ($node instanceof CellParagraph) {
            return $node;
        }
        foreach ((new NodeRead())->childList($node) as $child) {
            $found = $child instanceof Node ? self::firstCellParagraph($child) : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What the deleted array form of the writer's input read here, from `tests/fixtures/writer/array-form-reads.json`.
     */
    private static function arrayFormReads(string $key): mixed
    {
        $reads = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/writer/array-form-reads.json'), true);

        return is_array($reads) ? $reads[$key] ?? null : null;
    }
}
