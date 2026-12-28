<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-184: the fragments of a continued cell join to one text.
 */
final class JoinedCellTextTest extends TestCase
{
    public function testFragmentsJoinAroundOtherNodes(): void
    {
        $texts = [];
        foreach ((new NodeWalker(Carve::parse("| a |\n+ b |\n+ *c* d |\n+ e\\ |\n+ f |\n+ g |\n")))->all() as $node) {
            if ($node instanceof Text) {
                $texts[] = [$node->value, $node->pos === null];
            }
        }

        self::assertSame([['a b ', true], ['c', false], [' d e', true], ['f g', true]], $texts);
    }

    public function testLongContinuedCellIsLinear(): void
    {
        $small = self::cell(4000);
        $large = self::cell(32000);
        $excess = Linearity::excess(static fn () => Carve::parse($small), static fn () => Carve::parse($large), 8, 1);

        // A join that copies the text on each line reads about 16 here.
        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testAQuadraticJoinFails(): void
    {
        $parse = static fn (int $lines): Document => Carve::parse(self::cell($lines));

        self::assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($parse, 500));
    }

    private static function cell(int $lines): string
    {
        return "| start |\n" . str_repeat('+ ' . str_repeat('word ', 14) . "|\n", $lines);
    }
}
