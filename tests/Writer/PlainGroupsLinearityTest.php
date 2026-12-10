<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6119: the paragraphs of the #6082 reproduction were written group by group only after the whole-document
 * kind check, which is skipped from 64 KiB on, so a larger document ran the repair passes on every group and cost
 * about ten times as much per byte.
 */
final class PlainGroupsLinearityTest extends TestCase
{
    /**
     * @var string
     */
    private const UNIT = "\\[^[\\`[`[[^]\\[]][]\\[\n\n";

    public function testFormatAcrossTheKindCheckSizeIsLinear(): void
    {
        $small = str_repeat(self::UNIT, 1100);
        $large = str_repeat(self::UNIT, 3300);
        $excess = Linearity::excess(static fn () => Carve::format($small), static fn () => Carve::format($large), 3, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testFormatKeepsEachParagraphAsAuthored(): void
    {
        $source = str_repeat(self::UNIT, 40);

        // C2-W-088 Stage B: each group drops the backslash of its last bracket, as carve-js writes it.
        $this->assertSame(str_replace("[]\\[\n", "[][\n", substr($source, 0, -1)), Carve::format($source));
    }
}
