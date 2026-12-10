<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use ArrayObject;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\TypedNodePaths;
use MarkupCarve\Carve\Test\Diagnostics\Fixture\CountingRoot;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $root = new Document([$paragraph, $other], '3.0', pos: new Position(1, 5, 1, 5, 0, 44));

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
            '3.0',
            pos: new Position(1, 9, 1, 2, 0, 91),
        );
        $targets = [$positioned, $loose];

        $paths = (new TypedNodePaths())->collect($root, $targets);

        self::assertSame('/children/0/children/0', $paths[$positioned]);
        self::assertSame('/children/1/children/0', $paths[$loose]);
    }

    public function testResolveWalksOnlyForTargetsItHasNotSeen(): void
    {
        $first = new Paragraph([new Text('a')]);
        $second = new Paragraph([new Text('b')]);
        $third = new Paragraph([new Text('c')]);
        /** @var \ArrayObject<string, int> $reads */
        $reads = new ArrayObject();
        $root = new CountingRoot([$first, $second, $third], $reads);
        $paths = new TypedNodePaths();

        $found = $paths->resolve($root, [$first, $second]);
        self::assertSame('/children/0', $found[$first]);
        self::assertSame('/children/1', $found[$second]);
        self::assertSame(1, $reads['children']);

        $again = $paths->resolve($root, [$second, $first]);
        self::assertSame('/children/1', $again[$second]);
        self::assertSame(1, $reads['children']);

        $more = $paths->resolve($root, [$first, $third]);
        self::assertSame('/children/0', $more[$first]);
        self::assertSame('/children/2', $more[$third]);
        self::assertSame(2, $reads['children']);
    }

    public function testResolveStartsOverForAnotherRoot(): void
    {
        $shared = new Paragraph([new Text('x')]);
        $paths = new TypedNodePaths();

        $one = $paths->resolve(new Document([$shared], '3.0'), [$shared]);
        self::assertSame('/children/0', $one[$shared]);

        $two = $paths->resolve(new Document([new Paragraph([]), $shared], '3.0'), [$shared]);
        self::assertSame('/children/1', $two[$shared]);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function findingCounts(): array
    {
        $cases = [];
        foreach ([1, 8, 9, 40] as $count) {
            $cases["nested block ids x{$count}"] = ["> - > {#dup}\n>   > para\n", $count];
            $cases["inline ids x{$count}"] = ["> - > word [span]{#dupi} end\n", $count];
            $cases["footnotes x{$count}"] = ["[^n]: note\n", $count];
        }

        return $cases;
    }

    /**
     * Around the old eight-target switch, every finding path is the full walk's path of a node, in document order.
     */
    #[DataProvider('findingCounts')]
    public function testFindingPathsAreFullWalkPathsAtEveryCount(string $block, int $count): void
    {
        $source = str_repeat("filler\n\n" . $block . "\n", $count + 1);
        foreach ([true, false] as $positions) {
            $result = Carve::parseWithDiagnostics($source, positions: $positions);
            $all = [];
            foreach ((new TypedNodePaths())->collect($result->tree) as $path) {
                $all[$path] = true;
            }
            self::assertCount($count, $result->diagnostics);
            $order = new TypedNodePaths();
            $previous = null;
            foreach ($result->diagnostics as $entry) {
                $path = $entry->path;
                self::assertIsString($path);
                self::assertArrayHasKey($path, $all);
                if ($previous !== null) {
                    self::assertLessThan(0, $order->compare($previous, $path));
                }
                $previous = $path;
            }
        }
    }
}
