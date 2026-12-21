<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7563: tag runs batch next to pair requests, so a long chain settles inside the pair-round cap
 * (C2-W-146). Expected spellings match carve-js and carve-rs.
 */
final class PairChainTagRuns7563Test extends TestCase
{
    /**
     * @return array<string, array{int, string, string}>
     */
    public static function chains(): array
    {
        $cases = [];
        foreach ([32, 40] as $count) {
            $cases["highlight pair, {$count}"] = [$count, 'x =a=', 'x \=a='];
            $cases["trailing tag, {$count}"] = [$count, 'x =a= <b>', 'x \=a= \<b>'];
            $cases["glued attributes, {$count}"] = [$count, 'x =a={.c}', 'x =a\={.c}'];
            $cases["spaced attributes, {$count}"] = [$count, 'x =a= {.c}', 'x \=a= {.c}'];
        }

        return $cases;
    }

    #[DataProvider('chains')]
    public function testChainSettlesEveryOpener(int $count, string $tail, string $written): void
    {
        $input = str_repeat('=<b> =x =y=<a> ', $count) . $tail . "\n";
        $expected = str_repeat('\=\<b> \=x \=y=\<a> ', $count) . $written . "\n";

        $this->assertSame($expected, Carve::format($input));
        $this->assertSame($expected, Carve::format($expected));
        $this->assertSame(Carve::render($input), Carve::render($expected));
    }

    public function testPairRequestsKeepOtherFindingsInTheirOwnRound(): void
    {
        // A slash or star finding depends on the pair escapes of the round, so only tags join them.
        $this->assertSame("\\_z *\\_!_ [x](a) \\*b [x](a) \\*c\n", Carve::format('_z *_!_ [x](a) *b [x](a) *c'));
        $this->assertSame("a /\\_x_ [x](u) \\/foo bar\n", Carve::format('a /_x_ [x](u) /foo bar'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function gluedEquals(): array
    {
        return [
            'dot before the tag' => ['_a_ =a .=<a> .=b x=<a>', '\\_a_ \\=a .=\\<a> .=b x=\\<a>'],
            'parenthesis before the tag' => ['~a~ ,=b (=<a> .=b (=<a>', '\\~a~ ,\\=b (=\\<a> .=b (=\\<a>'],
            'dot before a later opener' => ['=a x=<a> =<a> .=b =a=', '\\=a x=\\<a> \\=\\<a> .\\=b \\=a='],
            'attributes before a later opener' => ['=a x=<a> =<a> {.c} .=b =a=', '\\=a x=\\<a> \\=\\<a> {.c} .\\=b \\=a='],
            'underscore before a later opener' => ['=a x=<a> =<a> _=b =a=', '\\=a x=\\<a> \\=\\<a> _\\=b \\=a='],
            'literal backslash before a later opener' => ['=a x=<a> =<a> \\\\=b =a=', '\\=a x=\\<a> \\=\\<a> \\\\\\=b \\=a='],
            'soft break before the tag' => ["_a_ =a .=<a> .=b\n<i> x=<a>", "\\_a_ \\=a .=\\<a> .=b\n\\<i> x=\\<a>"],
            'next line before the equals' => ["_a_ =a \u{0085}=<a> .=b x=<a>", "\\_a_ \\=a \u{0085}=\\<a> .=b x=\\<a>"],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bangPrefixes(): array
    {
        return [
            'bang alone' => ['<!<a <b>', '<!<a \\<b>'],
            'bang after a pair' => ['_a_ <!<a <b>', '\\_a_ <!<a \\<b>'],
            'bang and dash after a pair' => ['_a_ <!-<a <b>', '\\_a_ <!-<a \\<b>'],
            'later tag after the bang' => ['<!<a <c <b>', '<!<a \\<c \\<b>'],
        ];
    }

    #[DataProvider('bangPrefixes')]
    public function testAngleAfterABangIsNoFinding(string $input, string $written): void
    {
        $this->assertSame($written . "\n", Carve::format($input));
        $this->assertSame($written . "\n", Carve::format($written));
    }

    public function testRejectedTagBatchKeepsTheOrderedSpelling(): void
    {
        // Competing marks keep the rounds ordered, so a later failed readback has no batch to replay.
        $input = str_repeat('_a! <b> ', 50) . '_a! end_ {k="<i>"} (_';
        $output = Carve::format($input);

        $this->assertSame($output, Carve::format($output));
        $this->assertSame(Carve::render($input), Carve::render($output));
        $this->assertSame(50, substr_count($output, '\\<b>'));
    }

    #[DataProvider('gluedEquals')]
    public function testEqualsGluedToPunctuationKeepsTheOrderedRounds(string $input, string $written): void
    {
        // Escaping a later tag first would let its equals partner an earlier opener.
        $this->assertSame($written . "\n", Carve::format($input));
        $this->assertSame($written . "\n", Carve::format($written));
    }
}
