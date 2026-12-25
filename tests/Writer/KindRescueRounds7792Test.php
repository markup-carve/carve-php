<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (carve-php#7792, carve#7899): a round of the kind rescue repairs every place its failed parse asks for, so
 * the rounds do not grow with the places.
 */
final class KindRescueRounds7792Test extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(int): string}>
     */
    public static function shapes(): iterable
    {
        yield 'a brace before some closers' => [
            static fn (int $count): string => implode('', array_map(
                static fn (int $i): string => ($i % 3 ? '{=x ' : '') . '<b>*}</b>' . ($i % 5 === 0 ? ' <b>q</b>' : '')
                . (($i * $i * 7 + $i * 3) % 11 < 4 ? "\n" : ' '),
                range(0, $count - 1),
            )),
        ];

        yield 'another closer at the end' => [
            static fn (int $count): string => str_repeat('{=x <b>*}</b> ', $count) . '<sub>y *}</sub>',
        ];
    }

    /**
     * @param \Closure(int): string $items
     */
    #[DataProvider('shapes')]
    public function testParsesDoNotGrowWithTheItems(Closure $items): void
    {
        $few = self::parses($items(50));

        self::assertLessThanOrEqual(16, $few);
        self::assertLessThanOrEqual($few + 6, self::parses($items(200)));
    }

    public function testOneRoundRepairsEveryLine(): void
    {
        $line = "<strong>a &lt;/#x*}&gt; b</strong>\n";

        self::assertSame(self::parses(str_repeat($line, 5)), self::parses(str_repeat($line, 60)));
        WrittenAs::assert(
            str_repeat("{*a \\</\\#x\\*}> b*}\n", 5),
            Carve::importDocument('<p>' . rtrim(str_repeat($line, 5)) . '</p>', ...Opts::import(['from' => 'html']))->source,
        );
    }

    /**
     * @return int The parses of the whole group.
     */
    private static function parses(string $items): int
    {
        $session = new WriteSession(new TextWriteContext());
        $tree = Carve::importDocument("<p>{$items}</p>", ...Opts::import(['from' => 'html']))->tree;
        $session->writeWithDiagnostics($tree, readsSupplied: false);

        return $session->compare->positionedReads;
    }
}
