<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\Check\Counter;
use MarkupCarve\Carve\Writer\Check\Node;
use PHPUnit\Framework\TestCase;

final class CappedAuthoredCounterTest extends TestCase
{
    /**
     * @var string
     */
    private const LINE = "[a *[a][]*[x]: /u\n";

    public function testAuthoredFallbackKeepsSourceAfterTheInitialWriteLosesPairs(): void
    {
        foreach ([300, 683, 1820] as $copies) {
            $source = str_repeat(self::LINE, $copies);
            $written = Carve::format($source);
            self::assertSame($source, $written, "{$copies} copies");
            self::assertSame(self::ordered($source), $written, "{$copies} ordered rounds");
        }
    }

    public function testEqualPairCountsDoNotTakeTheAuthoredFallback(): void
    {
        foreach ([125, 910] as $copies) {
            $source = str_repeat(self::LINE, $copies);
            self::assertNotSame($source, Carve::format($source), "{$copies} copies");
        }
    }

    public function testCounterKeepsReferenceKeysAndPairAlignmentAtTheCap(): void
    {
        $line = "[[[a *[a][]*[x]: /u\n";
        foreach ([124, 125, 126] as $copies) {
            $source = str_repeat($line, $copies);
            $tree = Node::mirror(TreeEncoder::decodedWithOffsets(Engine::parse($source), $source));
            $paragraph = $tree->children()[0];
            $expected = Counter::treePairs($paragraph);
            $actual = Counter::pairs(explode("\n", substr($source, 0, -1)));
            self::assertNotNull($expected);
            self::assertSame($expected, $actual, "{$copies} copies");
            $unplaced = Node::mirror(TreeEncoder::decodedForWriter(Engine::parse($source)), '', true)->children()[0];
            self::assertSame(count($expected), Counter::treePairCount($unplaced), "{$copies} intended pairs");
        }
        self::assertNull(Counter::reportedKinds(
            [['link', 0, 3, 'a']],
            [['link', 0, 3, 'a{x}']],
            '[a]',
        ));
    }

    public function testLeadingSourceBytesKeepTheOrderedSpelling(): void
    {
        $body = str_repeat(self::LINE, 300);
        foreach (["\n", '  ', "\xEF\xBB\xBF"] as $prefix) {
            $source = $prefix . $body;
            $written = Carve::format($source);
            self::assertSame(self::ordered($source), $written, bin2hex($prefix));
        }
    }

    private static function ordered(string $source): string
    {
        $previous = getenv('CARVE_LEGACY_REPAIR');
        putenv('CARVE_LEGACY_REPAIR=1');
        try {
            return Carve::format($source);
        } finally {
            $previous === false ? putenv('CARVE_LEGACY_REPAIR') : putenv('CARVE_LEGACY_REPAIR=' . $previous);
        }
    }
}
