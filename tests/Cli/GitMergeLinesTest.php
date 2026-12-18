<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Merge\ConflictReason;
use MarkupCarve\Carve\Merge\GitWraps;
use MarkupCarve\Carve\TreeChanges;
use PHPUnit\Framework\TestCase;

final class GitMergeLinesTest extends TestCase
{
    private function check(string $base, string $ours, string $theirs, ?string $expected): void
    {
        $result = (new TreeChanges())->merge(
            Carve::parse($base, positions: false),
            Carve::parse($ours, positions: false),
            Carve::parse($theirs, positions: false),
            null,
            new GitWraps(),
        );
        if ($expected === null) {
            self::assertSame(ConflictReason::DeleteEdit, $result->conflicts[0]->reason);

            return;
        }
        self::assertNotNull($result->tree);
        self::assertSame($expected . "\n", Carve::write($result->tree));
    }

    public function testBothOrders(): void
    {
        foreach (
            [
                ["one\ntwo", 'one', "one\nred *bold*", null],
                ["a\nb", "A\\\nb", "a\\\nB", "A\\\nB"],
                ["a\nb *x\ny* c d", "A\nb *x\ny* c\nd", "a\nB *x Y* c d", "A\nB *x Y* c d"],
                ["a\nb *x* c\nd", "[a](u)\nb *x* c d", "a\nB *x* c", "[a](u)\nB *x* c"],
                ["see one\ntwo", "see [one](a)\ntwo", 'see [one](a)', 'see [one](a)'],
                ["= Title\n\nbody", '= Title', '= Updated', '= Updated'],
                ["one\ntwo", 'one [two](a)', 'one [two](a) and more', 'one [two](a) and more'],
                ['one two', 'one [two](a)', 'one [two](a) and more', 'one [two](a) and more'],
            ] as [$base, $left, $right, $expected]
        ) {
            $this->check($base, $left, $right, $expected);
            $this->check($base, $right, $left, $expected);
        }
    }

    public function testDeletedSiblingsAreNotAdditions(): void
    {
        foreach (
            [
                ["one\ntwo", 'one *new*', "one *new*\nTWO"],
                ["one\ntwo", 'one *new*', 'one *new* TWO'],
                ["one\ntwo", 'one', 'one red *bold*'],
                ["one\ntwo", 'one', 'one red'],
                ['one two three', '[one](a) [three](b)', '[one](a) *two* [three](b)'],
                ['one two three', 'one [two](a)', 'one [two](a) three and more'],
                ['one two *x* hello', 'one [two](a) *x* hi[more](url)', 'one [two](a) *x* hello[more](url)'],
                ["= Title\n\nBody", '= New title', "= New title\n\nBody edited\n\nMore"],
            ] as [$base, $left, $right]
        ) {
            foreach ([[$left, $right], [$right, $left]] as [$ours, $theirs]) {
                $result = (new TreeChanges())->merge(
                    Carve::parse($base),
                    Carve::parse($ours),
                    Carve::parse($theirs),
                    null,
                    new GitWraps(),
                );
                self::assertNull($result->tree);
            }
        }
    }

    public function testSeededTriples(): void
    {
        $seed = 8327;
        for ($i = 0; $i < 1000; $i++) {
            $seed = $seed * 48271 % 2147483647;
            $a = 'word' . $seed;
            $mark = $seed & 2 ? '*bold*' : '/italic/';
            $link = '[' . $a . '](url)';
            $shared = $a . ' ' . $link;
            $extra = $shared . ($seed & 4 ? ' and more' : ' ' . $mark);
            [$base, $left, $right, $expected] = match (($seed >> 3) % 4) {
                0 => ["$a\ntwo", $a, "$a\nred $mark", null],
                1 => ["$a\nb $mark c\nd", "$link\nb $mark c d", "$a\nB $mark c", "$link\nB $mark c"],
                2 => ["$a two", $shared, $extra, $extra],
                default => ["$a\nb\nc", "A\nb\nc", "$a\nb", "A\nb"],
            };
            if ($seed & 1) {
                $this->check($base, $left, $right, $expected);
            } else {
                $this->check($base, $right, $left, $expected);
            }
        }
    }
}
