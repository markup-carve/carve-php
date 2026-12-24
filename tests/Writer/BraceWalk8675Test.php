<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\Escape;
use MarkupCarve\Carve\Writer\Check\NestRounds;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#8675): the kind rescue walks back over the literal braces of a group in a few parses, not one each.
 */
final class BraceWalk8675Test extends TestCase
{
    /**
     * @var list<string>
     */
    private const OPENERS = ['{=x', '{^a', '{*b', '{--', 'a {.k', '{_u'];

    public function testTheTicketSourceIsUnchanged(): void
    {
        self::assertSame(
            "\\|=[.\n\\{=x *q* \\{=x *q*\n\\|= A |= B |\n\\|=\\{>^} A |\n\\> !\\[a\\](a.png)]{see}\n",
            Carve::importDocument(self::html(['{=x <b>q</b> ', '{=x <b>q</b> ']), ...Opts::import(['from' => 'html']))->source,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shapes(): iterable
    {
        yield 'one distance' => ['even'];
        yield 'words of any length between' => ['uneven'];
        yield 'openers of every kind' => ['mixed'];
        yield 'one text' => ['text'];
    }

    #[DataProvider('shapes')]
    public function testParsesDoNotGrowWithTheBraces(string $shape): void
    {
        $reads = [];
        foreach ([24, 96] as $count) {
            $html = self::html(array_map(static fn (int $i): string => self::item($shape, $i), range(1, $count)));
            $tree = Carve::importDocument($html, ...Opts::import(['from' => 'html']))->tree;
            $session = new WriteSession(new TextWriteContext());
            $written = $session->writeWithDiagnostics($tree, readsSupplied: false);
            self::assertStringNotContainsString(' {', $written->source);
            $reads[] = $session->compare->positionedReads;
        }

        self::assertLessThanOrEqual(40, $reads[0]);
        // Each doubling costs a jump or two; a parse per brace made these 72 more.
        self::assertLessThanOrEqual($reads[0] + 8, $reads[1]);
    }

    public function testEachBraceBelongsToTheNearestWalkBehindIt(): void
    {
        [$state, $texts] = self::texts(['{a {bc {', 'x', '{ {d {', '{e {f {g']);
        $rounds = new NestRounds($state, $texts);
        self::place($state, $rounds, [new Escape($texts[2], 5), new Escape($texts[3], 6)]);
        self::place($state, $rounds, [new Escape($texts[2], 2), new Escape($texts[3], 3)]);
        self::assertSame([], $rounds->next());
        self::place($state, $rounds, [new Escape($texts[2], 0), new Escape($texts[3], 0)]);

        $places = array_map(
            static fn (array $escapes): array => array_map(
                static fn (Escape $escape): array => [array_search($escape->node, $texts, true), $escape->at],
                $escapes,
            ),
            $rounds->next(),
        );
        self::assertSame([[[0, 7]], [[0, 3]], [[0, 0]]], $places);
    }

    public function testAWalkThatDidNotHoldWaitsLonger(): void
    {
        foreach ([false, true] as $held) {
            [$state, $texts] = self::texts([str_repeat('{ab{', 8)]);
            $rounds = new NestRounds($state, $texts);
            $foreseen = [];
            foreach ([31, 28, 27, 24, 23, 20, 19] as $at) {
                self::place($state, $rounds, [new Escape($texts[0], $at)]);
                $next = $rounds->next();
                if ($next !== []) {
                    $foreseen[] = [$at, count($next)];
                    if ($held) {
                        $rounds->held();
                    }
                }
            }
            self::assertSame($held ? [[27, 13], [23, 11], [19, 9]] : [[27, 13], [19, 9]], $foreseen);
        }
    }

    private static function item(string $shape, int $i): string
    {
        $pad = str_repeat('y', $i * $i % 11 + 1) . ' ';

        return match ($shape) {
            'even' => '{=x <b>q</b> ',
            'uneven' => $pad . '{=x <b>q</b> ',
            'mixed' => $pad . self::OPENERS[$i * $i % 7 % 6] . ' <b>q</b> ',
            default => $pad . '{=x ',
        };
    }

    /**
     * @param list<string> $items
     */
    private static function html(array $items): string
    {
        return "|=<a|\nSee </#fig-x-a>.\n" . implode('', $items) . "\n|= A |= B |\n|={>^} A |\n\n> ![a](a.png)";
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $state
     * @param \MarkupCarve\Carve\Writer\Check\NestRounds $rounds
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     */
    private static function place(WriterState $state, NestRounds $rounds, array $escapes): void
    {
        $state->roundState()->addEscapes($escapes);
        $rounds->add($escapes, true);
    }

    /**
     * @param list<string> $values
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\WriterState, list<\MarkupCarve\Carve\Writer\Check\Node>}
     */
    private static function texts(array $values): array
    {
        $children = array_map(static fn (string $value): Text => new Text($value), $values);
        $document = ReadonlyTree::written(new Document([new Paragraph($children)], '3.0'));
        $texts = array_values(array_filter(
            $document->children()[0]->children(),
            static fn (Node $node): bool => in_array($node->value, $values, true),
        ));

        return [new WriterState(new TreeSpell()), $texts];
    }
}
