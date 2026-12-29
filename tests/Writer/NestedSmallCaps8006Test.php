<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use ArrayObject;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Test\Support\CountedNode;
use MarkupCarve\Carve\Writer\EntryOrder;
use MarkupCarve\Carve\Writer\LineStarts;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\OmittedNodes;
use MarkupCarve\Carve\Writer\SplicedFallbacks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#8006: a heading in nested small caps took cubic time. These tests count the work and not the time.
 */
final class NestedSmallCaps8006Test extends TestCase
{
    /**
     * @var int
     */
    private const DEPTH = 60;

    public function testWritesTheHeadingAndReportsEachLevel(): void
    {
        $nodes = [new SoftBreak(), new Text('a')];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $nodes = [new SmallCaps($nodes)];
        }
        $tree = new Document([new Heading($nodes, 2)]);
        $written = Carve::writeWithDiagnostics($tree);
        $expected = [];
        $path = '/children/0/children/0';
        for ($level = 0; $level <= self::DEPTH; $level++) {
            $expected[] = $path;
            $path .= '/children/0';
        }

        self::assertSame("== a\n", $written->source);
        self::assertSame($expected, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics));
    }

    /**
     * @return iterable<string, array{array<\MarkupCarve\Carve\Ast\InlineContent>, int, int}> The content of the heading, how
     *   many nodes are lost, and the writes that take them out.
     */
    public static function nests(): iterable
    {
        $plain = [new Text('a')];
        $beside = [new Text('a')];
        $marked = [new Text('a')];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $plain = [new SmallCaps($plain)];
            $beside = [new Text('b'), new SmallCaps($beside), new Text('c')];
            $marked = [new Strong([new SmallCaps($marked)])];
        }

        yield 'small caps alone' => [$plain, self::DEPTH, 1];
        yield 'small caps with text beside them' => [$beside, self::DEPTH, 1];
        yield 'small caps with a pair around each' => [$marked, self::DEPTH, 1];

        // The next level can change whether the empty text is a loss.
        yield 'an empty text behind small caps' => [[new SmallCaps([new SmallCaps([new Text('a')]), new Text('')])], 2, 2];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $content
     * @param int $lost
     * @param int $rounds
     */
    #[DataProvider('nests')]
    public function testTakesTheNestOutOfTheTreeInOneRound(array $content, int $lost, int $rounds): void
    {
        $read = new NodeRead();
        $tree = new Document([new Heading($content, 2)]);
        $taken = 0;
        $round = 0;
        while (true) {
            $omitted = (new OmittedNodes($read))->in($tree);
            $tree = (new SplicedFallbacks($read, $tree))->omitting($omitted);
            if ($tree === null) {
                break;
            }
            $taken += count(array_filter($omitted));
            $round++;
        }

        self::assertSame($lost, $taken);
        self::assertSame($rounds, $round);
    }

    public function testSortsTheReportsOfANestWithOneReadOfEachNode(): void
    {
        $reads = new ArrayObject();
        $node = new CountedNode($reads);
        for ($level = 1; $level < self::DEPTH; $level++) {
            $node = new CountedNode($reads, [$node]);
        }
        $entries = [];
        $path = '/children/0';
        for ($level = 0; $level < self::DEPTH; $level++) {
            $path .= '/children/0';
            array_unshift($entries, new Diagnostic(
                new RecordCode('structure-unspellable'),
                Severity::Warning,
                Channel::RenderLoss,
                'lost',
                $path,
            ));
        }
        $sorted = EntryOrder::sort(new Document([new Heading([$node], 2)]), $entries);

        self::assertSame(array_reverse($entries), $sorted);
        self::assertLessThanOrEqual(2 * self::DEPTH, count($reads));
    }

    public function testReadsTheContentOfANestOnceForAllLevels(): void
    {
        $reads = new ArrayObject();
        $starts = new LineStarts(new NodeRead(), true, false);
        $nodes = [new SoftBreak(), new CountedNode($reads)];
        $opens = [];
        $levels = [];
        for ($level = 0; $level < self::DEPTH; $level++) {
            $nodes = [new SmallCaps($nodes)];
            $levels[] = $nodes;
        }
        foreach (array_reverse($levels) as $nodes) {
            $opens[] = $starts->opensWithBreak($nodes);
            $opens[] = !$starts->areBlank($nodes);
        }

        self::assertSame([true], array_values(array_unique($opens)));
        self::assertLessThan(self::DEPTH, count($reads));
    }

    /**
     * What a line block loses depends on the tree of each write, so its nests take one write for each level.
     */
    public function testKeepsTheReportsOfALineBlock(): void
    {
        $line = '{"type":"line","children":[{"type":"small_caps","children":[{"type":"emphasis","children":[{"type":'
            . '"inline_extension","name":"x.y","version":"1","children":[],"fallback":[{"type":"text","value":"\n"}]}]}]},'
            . '{"type":"small_caps","children":[{"type":"link","key":"k","namespace":"link","refForm":"shortcut","href":"/x",'
            . '"children":[]}]}]}';
        $blocks = '{"type":"line_block","children":[' . $line . ',{"type":"line","children":[{"type":"text","value":"\n"}]}]}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],'
            . '"children":[{"type":"definition_list","children":[{"type":"definition_description","children":[' . $blocks . ']}]}]}',
        ));

        self::assertSame([
            '/0',
            '/0/0/0/0/0',
            '/0/0/0/0/0/0',
            '/0/0/0/0/0/0/0',
            '/0/0/0/0/0/0/0/fallback/0/value',
            '/0/0/0/0/1',
            '/0/0/0/0/1/0',
            '/0/0/0/1/0/value',
        ], array_map(
            static fn (Diagnostic $entry): string => str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
    }
}
