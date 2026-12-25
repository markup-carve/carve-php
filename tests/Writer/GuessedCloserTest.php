<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: rounds of a kind rescue that ask at every second inline do not foresee the next one from that distance.
 */
final class GuessedCloserTest extends TestCase
{
    public function testACloserNoRoundAsksForStaysBare(): void
    {
        $html = '<p>' . str_repeat('<b>y *}</b> ', 6) . '<sub>y *}</sub> <b>y *}</b></p>';

        WrittenAs::assert(
            str_repeat('{*y \*}*} ', 6) . "{,y *},} {*y \\*}*}\n",
            Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source,
        );
    }

    /**
     * The `*}` in the emphasis keeps the walk from being foreseen, and that does not bring the distance back.
     */
    public function testAFailedForesightDoesNotBringTheDistanceBack(): void
    {
        $items = 'b b b-b b-b-b-z b b-b b b-b b-b-b-b b-i b-b b ';
        $html = strtr($items, ['b' => '<b>*}</b>', 'z' => '<b>*} z</b>', 'i' => '<i>*}</i>', '-' => ' é ']);
        $source = strtr(rtrim($items), ['b' => '{*\\*}*}', 'z' => '{*\\*} z*}', 'i' => '/*}/', '-' => ' é ']);

        WrittenAs::assert($source . "\n", Carve::importDocument("<p>{$html}</p>", ...Opts::import(['from' => 'html']))->source);
    }

    /**
     * The bare closer at the end keeps the windows from jumping, so the rounds before it need the distance.
     */
    public function testABareCloserAtTheEndDoesNotCostAParsePerItem(): void
    {
        $few = self::reads(30);

        self::assertLessThanOrEqual(25, $few);
        self::assertLessThanOrEqual($few + 6, self::reads(90));
    }

    /**
     * @return int The parses of the whole group.
     */
    private static function reads(int $count): int
    {
        $html = '<p>' . str_repeat('<b>y *}</b> ', $count) . '<sub>y *}</sub></p>';
        $session = new WriteSession(new TextWriteContext());
        $session->writeWithDiagnostics(Carve::importDocument($html, ...Opts::import(['from' => 'html']))->tree, readsSupplied: false);

        return $session->compare->positionedReads;
    }
}
