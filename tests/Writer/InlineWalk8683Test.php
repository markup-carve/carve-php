<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\Check\InlineList;
use MarkupCarve\Carve\Writer\Check\InlineWindows;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#8683): a kind rescue that asks for literal braces and closers by turns reads the group a few times,
 * not once per item.
 */
final class InlineWalk8683Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const CLOSERS = ['b' => '*', 'i' => '/', 'u' => '_', 'mark' => '=', 'sup' => '^'];

    public function testTheTicketSourceIsUnchanged(): void
    {
        self::assertSame(
            "\\|=[.\n\\{=x {*\\*}*}\n\\{=x {*\\*}*} \\{=x {*\\*}*}\n\\|= A |= B |\n\\|=\\{>^} A |\n\\> !\\[a\\](a.png)]{see}\n",
            self::source(self::label("{=x <b>*}</b>\n{=x <b>*}</b> {=x <b>*}</b> ")),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shapes(): iterable
    {
        foreach (['uneven', 'padded', 'closers', 'mixed', 'inside'] as $shape) {
            yield "{$shape} in a label" => ['label', $shape];
            yield "{$shape} in a paragraph" => ['paragraph', $shape];
        }

        yield 'even in a paragraph' => ['paragraph', 'even'];
        yield 'uneven in an emphasis' => ['emphasis', 'uneven'];
    }

    #[DataProvider('shapes')]
    public function testParsesOfTheGroupDoNotGrowWithTheItems(string $owner, string $shape): void
    {
        [$few] = self::reads($owner, $shape, 20);
        [$many, $windows] = self::reads($owner, $shape, 50);

        self::assertLessThanOrEqual(30, $few);
        // A round per item made these at least 20 more.
        self::assertLessThanOrEqual($few + 8, $many);
        self::assertLessThanOrEqual(4 * 50, $windows);
    }

    /**
     * The last window of a list ends at any distance from its end.
     */
    public function testNoLengthOfTheListEndsTheWalkEarly(): void
    {
        foreach (range(40, 56, 2) as $count) {
            self::assertLessThanOrEqual(30, self::reads('label', 'uneven', $count)[0], "{$count} items");
        }
    }

    /**
     * What the rounds never ask for stays bare: here the first braces, whose closers the rounds before the rescue took.
     */
    public function testAWalkLeavesTheBracesBareThatNoRoundAsksFor(): void
    {
        self::assertSame(
            str_repeat('{=x {*\*}*} ', 3) . rtrim(str_repeat('\{=x {*\*}*} ', 37)) . "\n",
            self::source('<p>' . str_repeat('{=x <b>*}</b> ', 40) . '</p>'),
        );
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function reaches(): iterable
    {
        yield 'inside the window' => ['y., ,,.y.y.y.,.,.,.y yy,.y.,.,., ,.y., ,,.y y, yy, , y.y ,,.y ,y., ,.yy y.,.,yy , y', 4, 25];

        yield 'between two windows' => ['y.y.y.y.y.y.y.,.yy,,yyy.,y,,y,y.yy,,.y yy,', 6, 10];

        yield 'behind the window' => ['y., ,,.y.y.y.,.,.,.y yy,.y.,.,., ,.y., ,,  . y.,,.  y., yy .,y ,y ,y.,.', 2, 21];
    }

    /**
     * Only the `,}` that ends a strong node early takes a backslash. A comparison that asks for nothing behind the first
     * node that ended early leaves the others to a later parse, which reads more of them amiss (carve#7899).
     */
    #[DataProvider('reaches')]
    public function testOnlyTheClosersThatEndANodeAreEscaped(string $items, int $escaped, int $closers): void
    {
        $html = preg_replace(['/y/', '/,/', '/[.]/'], ['<b>\\0 *}</b>', '<b>\\0}</b>', '. '], $items);
        $source = self::source("<p>{$html}</p>");

        self::assertSame($escaped, substr_count($source, '\\,}'));
        self::assertSame($closers, substr_count($source, ',}'));
    }

    /**
     * Braces and closers by turns, with other closers between them that have no brace.
     */
    public function testAWalkOfSeveralKindsWithLooseClosers(): void
    {
        $html = str_replace(['a', 'b'], ['<i>y /}</i>', '{=x <i>/}</i>'], 'aa aa b aaba b baababa aaa bbbb ab bb ');
        $source = self::source("<p>{$html}</p>");

        self::assertSame(13, substr_count($source, '{=x'));
        self::assertSame(13, substr_count($source, '\\{=x'));
        self::assertStringContainsString('\\{=x {/\\/}/}\\{=x {/\\/}/} {/y', $source);
    }

    /**
     * One round asks for the `*` of every `{*` in the list, those in front of the walk too.
     */
    public function testAWalkEndsWhereARoundReachesBack(): void
    {
        $items = "ab\n- b b b\n- b b a\n- a\n- a. b\n- b a. a b. a\n- a\n- b. a. ";
        $html = str_replace(['a', 'b'], ['{*<i>/}</i>', '{-- <i>/}</i>'], $items);
        $source = self::source("<p>{$html}</p>");

        self::assertSame(9, substr_count($source, '{\\*{'));
        self::assertSame(0, substr_count($source, '{*{'));
    }

    public function testNoWindowIsReadWhereTheBudgetIsSpent(): void
    {
        $nodes = array_map(static fn (int $i): Node => Node::text("{={$i} "), range(0, 39));
        $list = new InlineList(Node::of(NodeType::Paragraph, $nodes), $nodes, 0);
        $state = new WriterState(new TreeSpell());
        $state->shared->limit = 1;
        $state->shared->chars = 2;

        self::assertNull((new InlineWindows($state, $list))->last(0));
        self::assertSame(0, $state->compare->windowReads);
    }

    /**
     * A child that did not read back may stand behind the text a round asks at, but not farther in front of it.
     */
    public function testARoundThatSkipsAnUnreadChildEndsTheWalk(): void
    {
        $nodes = array_map(Node::text(...), ['a', 'b', 'c', 'd']);
        $read = array_map(Node::text(...), ['a', 'b c d']);
        $list = new InlineList(Node::of(NodeType::Paragraph, $nodes), $nodes, 0, $read);
        $state = new WriterState(new TreeSpell());

        self::assertTrue($list->leavesNoneBefore($state, 1));
        self::assertTrue($list->leavesNoneBefore($state, 2));
        self::assertFalse($list->leavesNoneBefore($state, 3));
    }

    /**
     * @return array{int, int} The parses of whole groups, and those of windows.
     */
    private static function reads(string $owner, string $shape, int $count): array
    {
        $items = implode('', array_map(static fn (int $i): string => self::item($shape, $i), range(0, $count - 1)));
        $html = match ($owner) {
            'label' => self::label($items),
            'emphasis' => "<p><i>{$items}</i></p>",
            default => "<p>{$items}</p>",
        };
        $session = new WriteSession(new TextWriteContext());
        $tree = Carve::importDocument($html, ...Opts::import(['from' => 'html']))->tree;
        $session->writeWithDiagnostics($tree, readsSupplied: false);
        $windows = $session->compare->windowReads;

        return [$session->compare->positionedReads - $windows, $windows];
    }

    private static function item(string $shape, int $i): string
    {
        $break = ($i * $i * 7 + $i * 3) % 11 < 4 ? "\n" : ' ';
        $pad = str_repeat('y', $i * $i % 11 + 1) . ' ';
        $tag = array_keys(self::CLOSERS)[$i * $i % 7 % 5];

        return match ($shape) {
            'even' => '{=x <b>*}</b> ',
            'padded' => "{$pad}{=x <b>*}</b> ",
            'closers' => "{=x <b>{$pad}*}</b> ",
            'mixed' => "{=x <{$tag}>" . self::CLOSERS[$tag] . "}</{$tag}>{$break}",
            'inside' => "<b>{=x *}</b>{$break}",
            default => "{=x <b>*}</b>{$break}",
        };
    }

    private static function label(string $items): string
    {
        return "|=<a|\nSee </#fig-x-a>.\n{$items}\n|= A |= B |\n|={>^} A |\n\n> ![a](a.png)";
    }

    private static function source(string $html): string
    {
        return Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source;
    }
}
