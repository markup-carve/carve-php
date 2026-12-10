<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fuzz find import-djot-slow: a text holding n braced openers `{*` with no closer behind them scanned the rest of the
 * text once per opener, so writing it cost n². A Djot import of 12 KB of nested `{*a` took 3 s, 48 KB took 60 s.
 */
final class BracedOpenerRunLinearityTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function shapes(): array
    {
        return [
            'strong text' => ['carve', '*a ', 'b*'],
            'strong text before a code span' => ['carve', '*a ', '`c` b*'],
            'emphasis text' => ['carve', '/a ', 'b/'],
            'djot nested strong' => ['djot', '{*a ', 'b'],
        ];
    }

    #[DataProvider('shapes')]
    public function testWriteIsLinear(string $from, string $open, string $close): void
    {
        $mark = $from === 'djot' ? '{*a ' : '{' . $open[0] . 'a ';
        $small = self::source($open, $mark, $close, $from, 250);
        $large = self::source($open, $mark, $close, $from, 2000);
        $excess = Linearity::excess(static fn () => self::write($small, $from), static fn () => self::write($large, $from), 8, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function canonical(): array
    {
        return [
            'openers without a closer' => ["*a {*a {*a b*\n"],
            'openers before a code span' => ["*a {*a {*a `c` b*\n"],
            'a closer in a later text' => ["{*a {*b `c` d*}*}\n"],
            'an empty pair' => ["*a {**} {*a b*\n"],
        ];
    }

    #[DataProvider('canonical')]
    public function testCanonicalFormIsKept(string $source): void
    {
        $this->assertSame($source, Carve::format($source));
    }

    private static function source(string $open, string $mark, string $close, string $from, int $count): string
    {
        $tail = $from === 'djot' ? str_repeat('*}', $count) : '';

        return $open . str_repeat($mark, $count) . $close . $tail . "\n";
    }

    private static function write(string $source, string $from): string
    {
        return $from === 'djot' ? Carve::importDocument($source, ...Opts::import(['from' => 'djot']))->source : Carve::format($source);
    }
}
