<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\Check;
use MarkupCarve\Carve\Writer\Check\Escape;
use MarkupCarve\Carve\Writer\Check\GroupWriter;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\Round;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class RepairBudgetTest extends TestCase
{
    public function testVerbatimReadbackDoesNotClearARepairBudgetRefusal(): void
    {
        $document = self::document();
        $writer = new WriterState(new TreeSpell());
        $writer->shared->limit = 10;
        $writer->shared->chars = 11;
        $writer->groupWriter = self::groupWriter('wrong');
        $writer->verbatimGroupWriter = self::groupWriter('expected');

        $writer->passes()->writeGroup($document, $document->children(), true);

        self::assertSame(['wrong'], $writer->lines);
        self::assertNotEmpty($writer->lossLog);
        self::assertSame(11, $writer->shared->chars);
    }

    public function testPlacedTrialEscapesDoNotMultiplyRetests(): void
    {
        $document = self::document();
        $group = $document->children();
        $text = $group[0]->children()[0];
        $writer = new WriterState(new TreeSpell());
        $writer->shared->limit = 10;
        $writer->abbreviations = ['key' => 'expansion'];
        $groupWriter = new class implements GroupWriter {
            public int $writes = 0;

            public function write(WriterState $writer, array $group): void
            {
                $this->writes++;
                $writer->lines = ['wrong'];
            }

            public function pairEscapes(WriterState $writer, array $group): array
            {
                return [];
            }
        };
        $writer->groupWriter = $groupWriter;
        $writer->trialLog = array_map(static fn (int $at): Escape => new Escape($text, $at), range(0, 7));
        $writer->roundState()->addEscapes($writer->trialLog);
        $check = new Check($writer);
        $check->losses[] = [$group[0], null];

        (new ReflectionMethod(Round::class, 'retestTrials'))->invoke($check->round(), $writer, $group, true);

        self::assertSame(0, $groupWriter->writes);
        self::assertSame(0, $writer->shared->chars);
    }

    private static function document(): Node
    {
        return ReadonlyTree::written([
            'type' => 'document',
            'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'expected']]]],
        ], '', true);
    }

    private static function groupWriter(string $line): GroupWriter
    {
        return new class ($line) implements GroupWriter {
            public function __construct(private string $line)
            {
            }

            public function write(WriterState $writer, array $group): void
            {
                $writer->lines = [$this->line];
            }

            public function pairEscapes(WriterState $writer, array $group): array
            {
                return [];
            }
        };
    }
}
