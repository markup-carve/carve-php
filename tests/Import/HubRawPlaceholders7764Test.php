<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\Hub\RawPlaceholders;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7764: an authored comment is never taken for a hub raw placeholder.
 */
final class HubRawPlaceholders7764Test extends TestCase
{
    /**
     * @var string
     */
    private const FENCE = '```';

    /**
     * Every spelling the hub has used or derives for its raw placeholders.
     *
     * @var array<string>
     */
    private const LOOKALIKES = ['carve-hub-raw-0', 'carve-hub-raw-1', 'carve-hub-raw-x0-0', 'carve-hub-raw-x1-0', 'carve-hub-raw-'];

    public function testKeepsTheCommentOfTheFixtureInput(): void
    {
        $fence = self::FENCE;
        $expected = "x `<!--carve-hub-raw-0-->`{=html}\n\n{$fence}=html\n<div>y</div>\n{$fence}\n";
        foreach (['markdown', 'gfm'] as $from) {
            $input = "x <!--carve-hub-raw-0-->\n\n<div>y</div>\n";
            $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => $from, 'math' => true]))->source, $from);
        }
        $djot = "x `<!--carve-hub-raw-0-->`{=html}\n\n{$fence} =html\n<div>y</div>\n{$fence}\n";
        $this->assertSame($expected, Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function lookalikes(): array
    {
        $fence = self::FENCE;
        $markdown = [
            static fn (string $c): string => "x {$c}\n\n<div>y</div>\n",
            static fn (string $c): string => "{$c}\n\n<div>y</div>\n",
            static fn (string $c): string => "- x {$c}\n<div>y</div>\n",
            static fn (string $c): string => "> x {$c}\n>\n> <div>y</div>\n",
            static fn (string $c): string => "| a |\n| - |\n| {$c} |\n\n<div>y</div>\n",
            static fn (string $c): string => "<!-- carve: :: t -->\n- x {$c}\n<!-- carve: -->\n\n<div>y</div>\n",
        ];
        $djot = [
            static fn (string $c): string => "x `{$c}`{=html}\n\n{$fence} =html\n<div>y</div>\n{$fence}\n",
            static fn (string $c): string => "{$fence} =html\n{$c}\n{$fence}\n\n{$fence} =html\n<div>y</div>\n{$fence}\n",
        ];
        $cases = [];
        foreach (self::LOOKALIKES as $mark) {
            $comment = "<!--{$mark}-->";
            foreach ($markdown as $index => $host) {
                foreach (['markdown', 'gfm'] as $from) {
                    $cases["{$from} {$mark} {$index}"] = [$from, $mark, $host($comment)];
                }
            }
            foreach ($djot as $index => $host) {
                $cases["djot {$mark} {$index}"] = ['djot', $mark, $host($comment)];
            }
        }

        return $cases;
    }

    #[DataProvider('lookalikes')]
    public function testWritesALookalikeAsAnyOtherComment(string $from, string $mark, string $input): void
    {
        $neutral = str_replace('carve-', 'plain-', $mark);
        $control = Carve::importDocument(str_replace($mark, $neutral, $input), ...Opts::import(['from' => $from]))->source;

        $imported = Carve::importDocument($input, ...Opts::import(['from' => $from]))->source;
        $this->assertSame(str_replace($neutral, $mark, $control), $imported);
    }

    public function testSpellsAMarkTheInputDoesNotHold(): void
    {
        $plain = new RawPlaceholders('text');
        $comment = $plain->add('html', "<div>y</div>\n");
        $this->assertSame('<!--carve-hub-raw-0-->', $comment);
        $this->assertSame("<div>y</div>\n", $plain->fromComment($comment, false)['value'] ?? null);
        $this->assertSame("<div>y</div>\n", $plain->fromComment($comment . "\n", true)['value'] ?? null);
        $this->assertNull($plain->fromComment($comment, true));
        $this->assertNull($plain->fromCommentData('carve-hub-raw-1'));

        $authored = new RawPlaceholders('<!--carve-hub-raw-0--> <!--carve-hub-raw-x0-0-->');
        $own = $authored->add('html', 'z');
        $this->assertSame('<!--carve-hub-raw-x1-0-->', $own);
        $this->assertNull($authored->fromComment('<!--carve-hub-raw-0-->', false));
        $this->assertNull($authored->fromComment('<!--carve-hub-raw-x0-0-->', false));
        $this->assertSame('z', $authored->fromComment($own, false)['value'] ?? null);
    }

    public function testChoosesAShortMarkInOnePass(): void
    {
        $this->assertSame('m', RawPlaceholders::unusedMark('text', 'm'));
        $this->assertSame('m-x1', RawPlaceholders::unusedMark('m', 'm'));
        $this->assertSame('m-x2', RawPlaceholders::unusedMark('m-x m-x1', 'm'));
        $this->assertSame('m-x1', RawPlaceholders::unusedMark('m-x9 m-x099', 'm'));
        $this->assertSame('m-x2', RawPlaceholders::unusedMark(str_repeat('m-x1 ', 100000), 'm'));
        $this->assertSame('m-x2', RawPlaceholders::unusedMark('m-x' . str_repeat('1', 20000), 'm'));
        $crowded = implode(' ', array_map(static fn (int $index): string => 'carve-hub-raw-x' . $index, range(0, 19999)));
        $mark = RawPlaceholders::unusedMark($crowded, 'carve-hub-raw');
        $this->assertStringNotContainsString($mark, $crowded);
        $this->assertSame('carve-hub-raw-x20000', $mark);
    }
}
