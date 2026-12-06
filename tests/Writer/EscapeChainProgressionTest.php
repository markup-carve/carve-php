<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\RoundTrace;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-133 (carve#7184): each line asks for two escapes, its `[` and the `/` of `/u`, one per round. The
 * rounds of that repeating chain go in batches that a real round confirms (carve-js#5976).
 */
final class EscapeChainProgressionTest extends TestCase
{
    public function testRepeatingChainTakesABatchPerRound(): void
    {
        $rounds = [];
        foreach ([60, 200] as $lines) {
            $count = 0;
            RoundTrace::$hook = static function () use (&$count): void {
                $count++;
            };
            try {
                $result = Carve::importDocument(
                    str_repeat('[', 400) . str_repeat("[a *[a][]*[x]: /u\n", $lines),
                    ...Opts::import(['from' => 'markdown']),
                );
            } finally {
                RoundTrace::$hook = null;
            }
            $rounds[$lines] = $count;
            self::assertSame([], $result->diagnostics);
            $written = explode("\n", $result->source);
            self::assertSame(array_fill(0, $lines - 2, '\[a /\[a][]/[x]: \/u'), array_slice($written, 1, $lines - 2));
            self::assertSame('\[a /\[a][]/[x]: /u', $written[$lines - 1]);
        }
        // One round per escape made about 280 more rounds for the 140 lines between them.
        self::assertLessThan(40, $rounds[200] - $rounds[60]);
    }
}
