<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\Passes;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\TestCase;

/**
 * The losses the carve-js writer reports while it writes stand in the writer state before the first round. The
 * outputs are those of carve-js `writeTreeWithStats(..., 'repair')`.
 */
final class WriteLossesTest extends TestCase
{
    /**
     * C2-W-112: a code span glued behind another one is lost as the run is written, so no round respells it and the
     * text behind takes no backslash.
     *
     * @return void
     */
    public function testCodeSpanGluedBehindAnother(): void
    {
        $paragraph = [
            'type' => 'paragraph',
            'children' => [
                ['type' => 'code', 'value' => ''],
                ['type' => 'code', 'value' => ''],
                ['type' => 'text', 'value' => '"'],
            ],
        ];

        $this->assertSame(['``"', true], self::repaired($paragraph));
    }

    /**
     * A paragraph with no content writes no line.
     *
     * @return void
     */
    public function testEmptyParagraph(): void
    {
        $this->assertSame(['', true], self::repaired(['type' => 'paragraph', 'children' => []]));
    }

    /**
     * @param array<string, mixed> $paragraph
     *
     * @return array{string, bool}
     */
    private static function repaired(array $paragraph): array
    {
        $document = Node::mirror(['type' => 'document', 'children' => [$paragraph]]);
        $w = new WriterState(new TreeSpell());
        $w->groupWriter = new TreeGroupWriter();
        Passes::writeGroup($w, $document, $document->children(), true);

        return [implode("\n", $w->lines), $w->lost !== []];
    }
}
