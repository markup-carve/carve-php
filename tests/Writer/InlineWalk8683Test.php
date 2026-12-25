<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Test\Support\WrittenSource;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve#8683): a group with literal braces and closers by turns is read a few times, not once per item.
 */
final class InlineWalk8683Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const CLOSERS = ['b' => '*', 'i' => '/', 'u' => '_', 'mark' => '=', 'sup' => '^'];

    public function testTheTicketSourceReadsBack(): void
    {
        WrittenAs::assert(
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
        $few = self::reads($owner, $shape, 20);
        $many = self::reads($owner, $shape, 50);

        self::assertLessThanOrEqual(30, $few);
        // A round per item made these at least 20 more.
        self::assertLessThanOrEqual($few + 8, $many);
    }

    public function testNoLengthOfTheListTakesMoreParses(): void
    {
        foreach (range(40, 56, 2) as $count) {
            self::assertLessThanOrEqual(30, self::reads('label', 'uneven', $count), "{$count} items");
        }
    }

    public function testBracesAndClosersOnOneLineReadBack(): void
    {
        WrittenAs::assert(
            str_repeat('{=x {*\*}*} ', 3) . rtrim(str_repeat('\{=x {*\*}*} ', 37)) . "\n",
            self::source('<p>' . str_repeat('{=x <b>*}</b> ', 40) . '</p>'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reaches(): iterable
    {
        yield 'many items' => ['y., ,,.y.y.y.,.,.,.y yy,.y.,.,., ,.y., ,,.y y, yy, , y.y ,,.y ,y., ,.yy y.,.,yy , y'];

        yield 'gaps' => ['y.y.y.y.y.y.y.,.yy,,yyy.,y,,y,y.yy,,.y yy,'];

        yield 'gaps and a loose end' => ['y., ,,.y.y.y.,.,.,.y yy,.y.,.,., ,.y., ,,  . y.,,.  y., yy .,y ,y ,y.,.'];
    }

    #[DataProvider('reaches')]
    public function testClosersOfSubscriptsAndStrongReadBack(string $items): void
    {
        $html = preg_replace(['/y/', '/,/', '/[.]/'], ['<b>\\0 *}</b>', '<b>\\0}</b>', '. '], $items);

        self::assertReadsBack("<p>{$html}</p>");
    }

    public function testClosersWithoutABraceBetweenOthersReadBack(): void
    {
        $html = str_replace(['a', 'b'], ['<i>y /}</i>', '{=x <i>/}</i>'], 'aa aa b aaba b baababa aaa bbbb ab bb ');

        self::assertReadsBack("<p>{$html}</p>");
    }

    public function testStarsAndDashesByTurnsReadBack(): void
    {
        $items = "ab\n- b b b\n- b b a\n- a\n- a. b\n- b a. a b. a\n- a\n- b. a. ";
        $html = str_replace(['a', 'b'], ['{*<i>/}</i>', '{-- <i>/}</i>'], $items);

        self::assertReadsBack("<p>{$html}</p>");
    }

    private static function reads(string $owner, string $shape, int $count): int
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

        return $session->compare->positionedReads;
    }

    private static function assertReadsBack(string $html): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        self::assertSame([], WrittenSource::losses($result->diagnostics));
        self::assertTrue(TreeEquality::equal(
            json_decode(Carve::encodeTree($result->tree), true),
            json_decode(Carve::encodeTree(Carve::parse($result->source)), true),
        ));
        self::assertSame($result->source, Carve::format($result->source));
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
