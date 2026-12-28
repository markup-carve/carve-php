<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fuzz finds: the pair tests of the writer (C2-W-146) and of lint read the whole text before each mark, and a run of
 * marks was measured again for each of its marks, so fmt of one long text line was quadratic (16 KB of `{_` took 26 s).
 */
final class PairScanLinearityTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function shapes(): array
    {
        return [
            'nested highlight' => ['{=', '=}'],
            'star run then pairs' => ['*', 'a*'],
            'underscore words' => ['a_', ''],
        ];
    }

    #[DataProvider('shapes')]
    public function testFormatIsLinear(string $unit, string $tail): void
    {
        $small = self::source($unit, $tail, 250);
        $large = self::source($unit, $tail, 2000);
        $excess = Linearity::excess(static fn () => Carve::format($small), static fn () => Carve::format($large), 8, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    #[DataProvider('shapes')]
    public function testLintIsLinear(string $unit, string $tail): void
    {
        $small = self::source($unit, $tail, 250);
        $large = self::source($unit, $tail, 2000);
        $options = ['upgrade' => true];
        $excess = Linearity::excess(
            static fn () => Carve::lint($small, Opts::of($options)),
            static fn () => Carve::lint($large, Opts::of($options)),
            8,
            1,
        );

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    /**
     * Braced openers turn quadratic only past about 2 KB, so 250 bytes stand against 8 KB. A scan of the whole
     * prefix at each opener reads about 3 here, linear work about 0.9.
     */
    public function testFormatOfBracedOpenersStaysFast(): void
    {
        $small = self::source('{_', '', 125);
        $large = self::source('{_', '', 4000);
        $excess = Linearity::excess(static fn () => Carve::format($small), static fn () => Carve::format($large), 32, 1, 3, 2.0);

        $this->assertLessThanOrEqual(2.0, $excess);
    }

    public function testAQuadraticFormatFails(): void
    {
        $format = static fn (int $count): string => Carve::format(self::source('{_', '', $count));

        $this->assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($format, 64, 16));
    }

    /**
     * carve#8423: each arrow that did not read back scanned the rest of the parse, which doubled the excess at this size.
     */
    public function testFormatOfEscapedArrowLinesIsLinear(): void
    {
        $small = str_repeat("^ \\---->\n", 1000);
        $large = str_repeat("^ \\---->\n", 4000);
        $excess = Linearity::excess(static fn () => Carve::format($small), static fn () => Carve::format($large), 4, 1, 3, 1.6);

        $this->assertLessThanOrEqual(1.6, $excess);
    }

    /**
     * carve#8423: each dash that did not read back counted the line ends before it again, 16 s at the larger size.
     */
    public function testFormatOfEscapedDashLinesIsLinear(): void
    {
        $small = str_repeat("^ \\---\n", 250);
        $large = str_repeat("^ \\---\n", 1000);
        $excess = Linearity::excess(static fn () => Carve::format($small), static fn () => Carve::format($large), 4, 1, 3, 1.6);

        $this->assertLessThanOrEqual(1.6, $excess);
    }

    public function testFormatKeepsTheTextOfTheShapes(): void
    {
        foreach ([['{_', ''], ['{=', ''], ['{~', ''], ['{=', '=}'], ['*', 'a*'], ['a_', ''], ['=a', '= ']] as [$unit, $tail]) {
            $source = self::source($unit, $tail, 40);
            $this->assertSame(Carve::render($source), Carve::render(Carve::format($source)), $unit . $tail);
        }
    }

    private static function source(string $unit, string $tail, int $count): string
    {
        return str_repeat($unit, $count) . str_repeat($tail, $tail === '' ? 0 : $count) . "\n";
    }
}
