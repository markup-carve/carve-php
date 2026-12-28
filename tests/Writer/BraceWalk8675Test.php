<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#8675): the literal braces of a group are repaired in a few parses, not one each.
 */
final class BraceWalk8675Test extends TestCase
{
    /**
     * @var list<string>
     */
    private const OPENERS = ['{=x', '{^a', '{*b', '{--', 'a {.k', '{_u'];

    public function testTheTicketSourceReadsBack(): void
    {
        WrittenAs::assert(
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

    #[DataProvider('neighbors')]
    public function testBracesBesideOthersReadBack(string $html, string $source): void
    {
        WrittenAs::assert($source, Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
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
}
