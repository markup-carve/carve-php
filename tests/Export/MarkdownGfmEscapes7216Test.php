<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class MarkdownGfmEscapes7216Test extends TestCase
{
    private static function markdown(string $source): string
    {
        return Carve::writeTo('markdown', Carve::parse($source));
    }

    private static function checkReadback(string $source): void
    {
        $readback = Carve::importDocument(self::markdown($source), ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame(Carve::render($source), Carve::render(Opts::doc($readback)), $source);
    }

    public function testReportedExamples(): void
    {
        self::assertSame("| `a\\\\|b` | z |\n| --- | --- |\n", self::markdown('|= `a\\|b` |= z |'));
        self::assertSame("*x*\\_y\nz\\_ w\n", self::markdown("/x/_y\nz_ w"));
        self::checkReadback('|= `a\\|b` |= z |');
        self::checkReadback("/x/_y\nz_ w");
    }

    public function testThousandTableAndUnderscoreVariants(): void
    {
        $left = ['a', 'word', '3', 'é', 'x_', 'x*', 'x~', 'x.', 'q!', 'long'];
        $right = ['b', 'tail', '4', 'é', '_x', '*x', '~x', '.x', '!q', 'end'];
        $tableCells = [
            static fn (string $value): string => "|= `{$value}` |= z |",
            static fn (string $value): string => "|= z |= `{$value}` |",
            static fn (string $value): string => "|= h |= z |\n| `{$value}` | q |",
            static fn (string $value): string => "|= h |= z |\n| q | `{$value}` |",
            static fn (string $value): string => "|= h |= z |= q |\n| q | `{$value}` | r |",
        ];
        $underscoreTexts = [
            static fn (string $a, string $b): string => "/x/_{$a}\n{$b}_ w",
            static fn (string $a, string $b): string => "lead /x/_{$a}\n{$b}_ w",
            static fn (string $a, string $b): string => "/x/_{$a}\n{$b}_ w tail",
            static fn (string $a, string $b): string => "{*x*}_{$a}\n{$b}_ w",
            static fn (string $a, string $b): string => "> /x/_{$a}\n> {$b}_ w",
        ];
        $checked = 0;
        foreach ($left as $a) {
            foreach ($right as $b) {
                foreach ($tableCells as $cell) {
                    self::checkReadback($cell("{$a}\\|{$b}"));
                    $checked++;
                }
                foreach ($underscoreTexts as $text) {
                    self::checkReadback($text($a, $b));
                    $checked++;
                }
            }
        }
        self::assertSame(1000, $checked);
    }
}
