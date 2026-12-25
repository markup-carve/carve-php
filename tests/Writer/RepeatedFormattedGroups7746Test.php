<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Check\GroupPassMemo;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7746: a format runs the pass of a repeated group once, and stops the authored-block trials that cannot
 * read back.
 */
final class RepeatedFormattedGroups7746Test extends TestCase
{
    /**
     * @var string
     */
    private const GROUP = ":::\n> - [\n- ][]\n:::\n";

    public function testRunsTheSamePassOnce(): void
    {
        [$passes, $reads] = $this->work(120);

        self::assertLessThan(20, $passes);
        self::assertLessThan(20, $reads);
    }

    public function testSettlesAGroupThatEndsInItsAuthoredSpellingAlone(): void
    {
        [, $reads] = $this->work(240);

        self::assertLessThan(8, $reads);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mixed(): array
    {
        $group = self::GROUP;

        return [
            'equal groups' => ["$group\n$group\n$group", "$group\n$group\n$group"],
            'equal trees from another source' => ["$group\n:::\n> * [\n- ][]\n:::\n\n$group", "$group\n:::\n> * [\n- ][]\n:::\n\n$group"],
            'equal trees, one with a blank before its lazy line' => [
                "$group\n$group\n:::\n> - [\n - ][]\n:::\n\n$group\n$group",
                "$group\n$group\n:::\n> - [\n - ][]\n:::\n\n$group\n$group",
            ],
            'a loss-free block first' => ["\\*a\\*\n\n$group\n$group", "\\*a*\n\n$group\n$group"],
        ];
    }

    #[DataProvider('mixed')]
    public function testKeepsTheOutputOfEachGroup(string $source, string $expected): void
    {
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame($expected, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    public function testKeepsNoPassOfALongGroupOrBesideExtensions(): void
    {
        self::assertFalse((new GroupPassMemo(true, false))->takes(2048));
        self::assertFalse((new GroupPassMemo(false, false))->takes(10));
        self::assertTrue((new GroupPassMemo(true, false))->takes(10));
    }

    /**
     * @return array{int, int} The group passes and the reads with positions of one format.
     */
    private function work(int $groups): array
    {
        $source = implode("\n", array_fill(0, $groups, self::GROUP));
        $session = new WriteSession(new TextWriteContext());
        self::assertSame($source, $session->format($source));

        return [$session->groupPassesRun, $session->compare->positionedReads];
    }
}
