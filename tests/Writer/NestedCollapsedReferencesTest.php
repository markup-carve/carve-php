<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\Compare;
use MarkupCarve\Carve\Writer\Check\Escape;
use MarkupCarve\Carve\Writer\Check\NestRounds;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\ParseCache;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\CodeAcrossCloser;
use MarkupCarve\Carve\Writer\CollapsedReads;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\RepairTrace;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\TestCase;
use WeakMap;

/**
 * C2-W-010, C2-W-133: collapsed references nested in one paragraph are spelled once per form, and surplus backslashes
 * are taken out of the settled lines only.
 */
final class NestedCollapsedReferencesTest extends TestCase
{
    /**
     * @var string
     */
    private const LINE = '^[[^[^[]][]^[\][\^a](u)\^[a]' . "\n";

    /**
     * C2-W-088, C2-W-125: without its source the line takes the forms of the caret pairs first (carve#8648).
     */
    public function testATreeOfTheLineIsWrittenWithEachCaretPairCounted(): void
    {
        foreach ([1, 2, 5] as $count) {
            $tree = Carve::parse(str_repeat(self::LINE, $count), null, false);
            $source = str_repeat('^[[^[^[]][]^[\][\^a](u)^[a\\]' . "\n", $count - 1) . '^[[^[^[]][]^\[\][\^a](u)^\[a\]' . "\n";
            $written = Carve::writeWithDiagnostics($tree);

            self::assertSame([$source, []], [$written->source, $written->diagnostics]);
        }
        // C2-W-088: the authored line stays only where the repair stops, so a format writes the same form.
        self::assertSame('^[[^[^[]][]^\[\][\^a](u)^\[a\]' . "\n", Carve::format(self::LINE));
    }

    public function testRoundsReadTheParagraphABoundedNumberOfTimes(): void
    {
        $source = str_repeat(self::LINE, 40);
        $tree = Carve::parse($source, null, false);
        $session = new WriteSession(new TextWriteContext());
        $written = $session->writeWithDiagnostics($tree, readsSupplied: false);

        self::assertSame([], $written->diagnostics);
        self::assertSame('79d01a170456108a7b76be3e3310b25c', md5($written->source));
        // One parse per surplus backslash of each round made these 225; the write that counts the caret pairs adds 4.
        self::assertLessThanOrEqual(68, $session->compare->positionedReads);
    }

    /**
     * The parses that take out backslashes count against the budget, also after the pass that is kept.
     */
    public function testPruneThatSpendsTheBudgetRefusesTheGroup(): void
    {
        $document = ReadonlyTree::written(Carve::parse(str_repeat(self::LINE, 2), null, false));
        $refusals = [];
        foreach ([940, 1_200] as $limit) {
            $writer = self::repaired($document, $limit);
            $refusals[$limit] = [$writer->exhausted(), $writer->lossLog !== []];
        }

        self::assertSame([940 => [true, true], 1_200 => [false, false]], $refusals);
    }

    public function testPassThatIsNotKeptLeavesThePassMemoUsable(): void
    {
        $document = ReadonlyTree::written(new Document([new Heading([new Text('   y')], 2)], '3.0'));

        self::assertSame(32, self::repaired($document, 1_000)->shared->rewritten);
    }

    public function testAnswersAreAskedOncePerForm(): void
    {
        $reads = new CollapsedReads();
        $link = new Text('a');
        $asked = 0;
        $answer = static function () use (&$asked): ?string {
            $asked++;

            return null;
        };
        for ($round = 0; $round < 3; $round++) {
            self::assertNull($reads->shape('a', '[a][]', $answer));
            self::assertNull($reads->label($link, 'a', $answer));
        }
        self::assertSame(2, $asked);

        $reads->shape('b', '[a][]', $answer);
        $reads->label($link, 'b', $answer);
        $reads->label(new Text('a'), 'a', $answer);
        self::assertSame(5, $asked);
    }

    public function testFullStoreStartsAgain(): void
    {
        $reads = new CollapsedReads();
        $link = new Text('a');
        $long = str_repeat('x', 3_000_000);
        $asked = 0;
        $answer = static function () use (&$asked): string {
            $asked++;

            return 'k';
        };
        foreach (['a', 'b', 'a'] as $lead) {
            self::assertSame('k', $reads->shape('', $lead . $long, $answer));
            self::assertSame('k', $reads->label($link, $lead . $long, $answer));
        }
        self::assertSame(6, $asked);
    }

    /**
     * A nest asks at each level whether the levels inside it hold a tick.
     */
    public function testNestIsSearchedForTicksOnce(): void
    {
        $tree = Carve::parse("[[[a][]][]][] b\n", null, false);
        $nest = $tree->children[0]->children;
        $ticks = new WeakMap();
        $closer = new CodeAcrossCloser(new NodeRead(), false, $ticks);

        self::assertSame([], $closer->lost($nest));
        // The two outer levels; the innermost holds only text.
        self::assertCount(2, $ticks);
        self::assertSame([], $closer->lost($nest));
        self::assertCount(2, $ticks);
    }

    public function testLongTreesOfRecentRoundsAreBoundedByTheirSource(): void
    {
        $cache = new ParseCache();
        $tree = Carve::parse("a\n", null, false);
        $sources = array_map(static fn (int $at): string => str_repeat((string)$at, 33_000), range(0, 7));
        foreach ($sources as $source) {
            $cache->rememberRecent($source, $tree);
        }
        $kept = array_filter($sources, static fn (string $source): bool => $cache->recentTree($source) !== null);

        self::assertSame([2, 3, 4, 5, 6, 7], array_keys($kept));
    }

    /**
     * C2-W-133: a replayed pass is charged for its parse as the pass was; the tree is made when it is read.
     */
    public function testReplayedParseIsChargedWithoutItsTree(): void
    {
        $writer = new WriterState(new TreeSpell());
        $writer->passMemoState()->chargeParse("a *b*\n", true, true);
        $cache = $writer->shared->parseCache;
        self::assertSame([1, 6], [$writer->shared->parses, $writer->shared->chars]);
        self::assertSame([], $cache->trees);

        $tree = Compare::parseChunk($writer, "a *b*\n");
        self::assertSame($tree, Compare::parseChunk($writer, "a *b*\n"));
        self::assertCount(2, $tree->children()[0]->children());
        self::assertSame([1, 6], [$writer->shared->parses, $writer->shared->chars]);
    }

    public function testRoundsOfANestContinueLevelByLevel(): void
    {
        [$state, $texts] = self::nest(8);
        $rounds = new NestRounds($state, $texts);
        $round = static fn (int $level): array => [new Escape($texts[$level], 2), new Escape($texts[$level], 0)];

        $rounds->add($round(0), true);
        $rounds->add($round(1), true);
        self::assertSame([], $rounds->next());
        $rounds->add($round(2), true);
        $places = array_map(
            static fn (array $escapes): array => array_map(
                static fn (Escape $escape): array => [array_search($escape->node, $texts, true), $escape->at],
                $escapes,
            ),
            $rounds->next(),
        );
        self::assertSame([[[3, 0], [3, 2]], [[4, 0], [4, 2]], [[5, 0], [5, 2]], [[6, 0], [6, 2]], [[7, 0], [7, 2]]], $places);
        self::assertSame([], $rounds->next());
    }

    public function testRoundWithAnotherChangeEndsTheTrail(): void
    {
        [$state, $texts] = self::nest(8);
        $rounds = new NestRounds($state, $texts);
        $rounds->add([new Escape($texts[0], 0)], true);
        $rounds->add([new Escape($texts[1], 0)], true);
        $rounds->add([new Escape($texts[2], 0)], false);
        $rounds->add([new Escape($texts[3], 0)], true);
        self::assertSame([], $rounds->next());
    }

    public function testMarkedSourceIsReadWithoutItsPositions(): void
    {
        $trace = new RepairTrace(marker: "\x01");
        $marked = $trace->inlineNode($trace->bareText('^[a', '/children/0'), '/children/0', 'text');

        self::assertSame($trace->decode($marked)['source'], $trace->source($marked));
        self::assertSame('^[a', $trace->source($marked));
        self::assertTrue($trace->startsWithCaret($marked));
        self::assertFalse($trace->startsWithCaret($trace->bareText('a^', '/children/1')));
        self::assertFalse($trace->startsWithCaret(''));
    }

    private static function repaired(Node $document, int $limit): WriterState
    {
        $writer = new WriterState(new TreeSpell());
        $writer->groupWriter = new TreeGroupWriter();
        $writer->shared->limit = $limit;
        $writer->passes()->repairGroup($document, $document->children(), true);

        return $writer;
    }

    /**
     * @return array{\MarkupCarve\Carve\Writer\Check\WriterState, list<\MarkupCarve\Carve\Writer\Check\Node>}
     */
    private static function nest(int $levels): array
    {
        $children = array_map(static fn (): Text => new Text('[a['), range(1, $levels));
        $document = ReadonlyTree::written(new Document([new Paragraph($children)], '3.0'));
        $texts = array_values(array_filter(
            $document->children()[0]->children(),
            static fn (Node $node): bool => $node->value === '[a[',
        ));

        return [new WriterState(new TreeSpell()), $texts];
    }
}
