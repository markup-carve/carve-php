<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A run of complete and unclosed tags, or of unclosed marks beside smart punctuation, takes the same number of lint rounds
 * (C2-W-146) at any length, as each round writes and reads the whole group again.
 */
final class UnclosedTagRoundsTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function runs(): array
    {
        return [
            'an attribute' => ['', '<a href="x"> <b ', '\<a href="x"> \<b ', '\<a href="x"> <b'],
            'no attribute' => ['', '<a> <b ', '\<a> \<b ', '\<a> <b'],
            'a word in the unclosed tag' => ['', '<a> <b c ', '\<a> \<b c ', '\<a> <b c'],
            'two unclosed tags' => ['', '<a> <b <c ', '\<a> \<b \<c ', '\<a> <b <c'],
            'a comparison in the unclosed tag' => ['', '<a> <b <3 ', '\<a> <b <3 ', '\<a> <b <3'],
            'a strong span between' => ['', '<a> *x* <b ', '\<a> *x* \<b ', '\<a> *x* <b'],
            'a strong span in the unclosed tag' => ['', '<a> <b *x* ', '\<a> \<b *x* ', '\<a> <b *x*'],
            'a list item' => ['- ', '<a> <b ', '\<a> \<b ', '\<a> <b'],
            'a heading' => ['= ', '<a> <b ', '\<a> \<b ', '\<a> <b'],
            'a quote' => ['> ', '<a> <b ', '\<a> \<b ', '\<a> <b'],
            'a table cell' => ['| ', '<a> <b ', '\<a> \<b ', '\<a> <b |'],
            'a mark beside quotes' => ['', '*x "q" ', '\*x "q" ', '\*x "q"'],
            'a mark beside an apostrophe' => ['', "*x it's ", "\\*x it's ", "\\*x it's"],
            'a mark beside a dash' => ['- ', '/x a -- b ', '\/x a -- b ', '\/x a -- b'],
            'a mark beside an ellipsis' => ['> ', '*x ... ', '\*x ... ', '\*x ...'],
            'a mark beside a symbol' => ['', '*x :a: ', '\*x :a: ', '\*x :a:'],
        ];
    }

    #[DataProvider('runs')]
    public function testRoundsDoNotGrowWithTheRun(string $open, string $unit, string $written, string $last): void
    {
        $reads = [];
        foreach ([4, 64] as $count) {
            $session = new WriteSession(new TextWriteContext());
            $source = $open . str_repeat($unit, $count) . ($open === '| ' ? '|' : '') . "\n";

            self::assertSame($open . str_repeat($written, $count - 1) . $last . "\n", $session->format($source));
            $reads[] = [$session->compare->positionedReads, $session->groupPassesRun];
        }
        self::assertSame($reads[0], $reads[1]);
    }
}
