<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\Check\BraceStream;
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

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function neighbors(): iterable
    {
        yield 'a brace that opens nothing' => [
            '<p>x <mark>{=x {test ' . str_repeat('{=x ', 8) . 'a</mark></p>',
            'x {=\{=x {test ' . str_repeat('\{=x ', 8) . "a=}\n",
        ];

        yield 'text between two nodes' => [
            '<blockquote>' . self::mark(10) . '<p>foo {=x</p>' . self::mark(7) . '</blockquote>',
            '> {=' . str_repeat('\{=x ', 10) . "a=}\n>\n> foo {=x\n>\n> {=" . str_repeat('\{=x ', 7) . "a=}\n",
        ];

        yield 'a node that forms before its first brace' => [
            '<blockquote><p><mark>{test ' . str_repeat('{=x ', 6) . 'a</mark></p>' . self::mark(14) . '</blockquote>',
            '> {={test ' . str_repeat('\{=x ', 6) . "a=}\n>\n> {=" . str_repeat('\{=x ', 14) . "a=}\n",
        ];

        yield 'a brace the round before the first opener takes' => [
            '<mark>{=x {t {t ' . str_repeat('{=x ', 6) . '<b>a</b> ' . str_repeat('{=x ', 3) . 'z</mark>',
            '{=\{=x {t \{t ' . str_repeat('\{=x ', 6) . '*a* ' . str_repeat('\{=x ', 3) . "z=}\n",
        ];

        yield 'a brace at the distance of the others that opens another kind' => [
            '<p><mark>' . str_repeat('{=x ', 6) . '<sup>a</sup> '
                . str_repeat('{=x ', 3) . '{^a {^a ' . str_repeat('{=x ', 6) . 'z</mark></p>',
            '{=' . str_repeat('\{=x ', 6) . '{^a^} ' . str_repeat('\{=x ', 3) . '{^a \{^a ' . str_repeat('\{=x ', 6) . "z=}\n",
        ];

        yield 'a kind of brace only the other paragraph has asked for (carve#8709)' => [
            '<blockquote><p><mark>{=x {_u {=x {^a {^a ' . str_repeat('{=x ', 9) . 'z</mark></p><p><sup>'
                . str_repeat('{^a ', 7) . '{=x ' . str_repeat('{^a ', 6) . 'z</sup></p></blockquote>',
            '> {=\{=x {_u \{=x {^a \{^a ' . str_repeat('\{=x ', 9) . "z=}\n>\n> {^"
                . str_repeat('\{^a ', 7) . '\{=x ' . str_repeat('\{^a ', 6) . "z^}\n",
        ];
    }

    /**
     * The rounds never ask for these braces, so a jump over the rounds leaves them bare too.
     */
    #[DataProvider('neighbors')]
    public function testAJumpLeavesOtherBracesBare(string $html, string $source): void
    {
        self::assertSame($source, Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
    }

    public function testAWalkEndsWithItsShortestStream(): void
    {
        [$state, $texts] = self::texts([str_repeat('{', 9), str_repeat('{', 6)]);
        $rounds = new NestRounds($state, $texts);
        foreach ([[8, 5], [7, 4], [6, 3]] as $places) {
            self::assertSame([], $rounds->next());
            self::place($state, $rounds, $texts, $places);
        }

        $foreseen = array_map(static fn (array $escapes): array => array_column($escapes, 'at'), $rounds->next());
        self::assertSame([[5, 2], [4, 1], [3, 0]], $foreseen);
    }

    public function testAWalkThatDidNotHoldWaitsLonger(): void
    {
        foreach ([false, true] as $held) {
            [$state, $texts] = self::texts([str_repeat('{ab{', 8)]);
            $rounds = new NestRounds($state, $texts);
            $foreseen = [];
            foreach ([31, 28, 27, 24, 23, 20, 19] as $at) {
                self::place($state, $rounds, $texts, [$at]);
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

    private static function mark(int $braces): string
    {
        return '<p><mark>' . str_repeat('{=x ', $braces) . 'a</mark></p>';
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
     * Places one brace of each text, as a round that records their streams does.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $state
     * @param \MarkupCarve\Carve\Writer\Check\NestRounds $rounds
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     * @param list<int> $places
     */
    private static function place(WriterState $state, NestRounds $rounds, array $texts, array $places): void
    {
        $escapes = [];
        $streams = [];
        foreach ($places as $index => $at) {
            $escapes[] = $escape = new Escape($texts[$index], $at);
            $streams[spl_object_id($escape)] = new BraceStream($texts[$index], [$texts[$index]], null);
        }
        $state->roundState()->addEscapes($escapes);
        $rounds->add($escapes, true, $streams);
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
