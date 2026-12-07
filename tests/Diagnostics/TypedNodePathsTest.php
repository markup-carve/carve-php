<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\TypedNodePaths;
use PHPUnit\Framework\TestCase;

final class TypedNodePathsTest extends TestCase
{
    private const SOURCE = <<<'CRV'
        # Title {#t}

        > quote with *strong `code`* and [^n]
        >
        > - item one
        > - item two
        >   1. nested [link](/x)

        | a | b |
        | c | d |

        ::: note
        para in a directive
        :::

        [^n]: note body
          with more

        [^n]: second definition
        CRV;

    public function testTargetPathsMatchTheFullWalkAtEveryDepth(): void
    {
        foreach ([true, false] as $positions) {
            $root = Carve::parse(self::SOURCE, positions: $positions);
            $all = (new TypedNodePaths())->collect($root);
            $nodes = [];
            foreach ($all as $node => $path) {
                $nodes[] = $node;
            }
            self::assertGreaterThan(20, count($nodes));

            foreach ([1, 3, 9, count($nodes)] as $step) {
                $targets = [];
                for ($at = count($nodes) - 1; $at >= 0; $at -= $step) {
                    $targets[] = $nodes[$at];
                }
                $paths = (new TypedNodePaths())->collect($root, $targets);
                self::assertCount(count($targets), $paths);
                foreach ($targets as $target) {
                    self::assertSame($all[$target], $paths[$target]);
                }
            }
        }
    }

    public function testManyTopLevelTargetsTakeTheirChildIndex(): void
    {
        $source = str_repeat("Text [^a] here.\n\n[^a]: Body.\n\n", 40);
        foreach ([true, false] as $positions) {
            $result = Carve::parseWithDiagnostics($source, positions: $positions);
            $paths = array_map(static fn ($entry): ?string => $entry->path, $result->diagnostics);

            self::assertCount(39, $paths);
            self::assertSame('/children/3', $paths[0]);
            self::assertSame('/children/79', $paths[38]);
        }
    }

    public function testATargetOutsideItsParentRangeIsStillFound(): void
    {
        $outside = new Text('late', pos: new Position(5, 5, 1, 5, 40, 44));
        $sibling = new Text('early', pos: new Position(1, 1, 1, 6, 0, 5));
        $paragraph = new Paragraph([$sibling, $outside], pos: new Position(1, 1, 1, 6, 0, 5));
        $other = new Paragraph([new Text('x', pos: new Position(3, 3, 1, 2, 10, 11))], pos: new Position(3, 3, 1, 2, 10, 11));
        $root = new Document([$paragraph, $other], '2.0', pos: new Position(1, 5, 1, 5, 0, 44));

        $paths = (new TypedNodePaths())->collect($root, [$outside, $other]);

        self::assertSame('/children/0/children/1', $paths[$outside]);
        self::assertSame('/children/1', $paths[$other]);
    }

    public function testNoTargetsGiveNoPaths(): void
    {
        $root = Carve::parse("para\n");

        self::assertCount(0, (new TypedNodePaths())->collect($root, []));
    }

    public function testAnUnpositionedTargetTurnsTheRangeCheckOff(): void
    {
        $loose = new Text('loose');
        $positioned = new Text('pos', pos: new Position(1, 1, 1, 4, 0, 3));
        $root = new Document(
            [
                new Paragraph([$positioned], pos: new Position(1, 1, 1, 4, 0, 3)),
                new Paragraph([$loose], pos: new Position(9, 9, 1, 2, 90, 91)),
            ],
            '2.0',
            pos: new Position(1, 9, 1, 2, 0, 91),
        );
        $targets = [$positioned, $loose];

        $paths = (new TypedNodePaths())->collect($root, $targets);

        self::assertSame('/children/0/children/0', $paths[$positioned]);
        self::assertSame('/children/1/children/0', $paths[$loose]);
    }
}
