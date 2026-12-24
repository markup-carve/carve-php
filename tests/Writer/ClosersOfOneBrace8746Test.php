<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088 (markup-carve/carve#8746): the parses of a kind rescue do not grow with the items where one literal brace
 * stands before several closers.
 */
final class ClosersOfOneBrace8746Test extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function items(): iterable
    {
        yield 'four equal closers' => ['{=x ' . str_repeat('<b>*}</b> ', 4)];

        yield 'closers of two kinds' => ['{=x <b>*}</b> <s>~}</s> <b>*}</b> '];
    }

    #[DataProvider('items')]
    public function testParsesOfTheGroupDoNotGrowWithTheItems(string $item): void
    {
        $few = self::reads($item, 20);

        self::assertLessThanOrEqual(30, $few);
        self::assertLessThanOrEqual($few + 8, self::reads($item, 80));
    }

    private static function reads(string $item, int $count): int
    {
        $html = '<p>' . str_repeat($item, $count) . '</p>';
        $tree = Carve::importDocument($html, ...Opts::import(['from' => 'html']))->tree;
        $session = new WriteSession(new TextWriteContext());
        $session->writeWithDiagnostics($tree, readsSupplied: false);

        return $session->compare->positionedReads - $session->compare->windowReads;
    }
}
