<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7404 (port of carve-js#6111): the Markdown and ANSI exports keep the task box of an ordered list item, as
 * they do for a bullet item.
 */
final class OrderedTaskBox7404PortTest extends TestCase
{
    private static function md(string $source): string
    {
        return (new MarkdownExporter())->export(Carve::parse($source))->output;
    }

    private static function ansi(string $source): string
    {
        return (new AnsiExporter())->export(Carve::parse($source), Opts::of(['useColors' => false]))->output;
    }

    public function testWritesTheTicketInputInMarkdown(): void
    {
        self::assertSame("1. [x] a\n2. [ ] b\n\n- [x] c\n", self::md("1. [x] a\n2. [ ] b\n\n- [x] c\n"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function markdownCases(): array
    {
        return [
            'paren delimiter, upper X' => ["3) [X] a\n4) [ ] b\n", "3) [x] a\n4) [ ] b\n"],
            'loose item' => ["1. [x] a\n\n   more\n2. [ ] b\n", "1. [x] a\n\n   more\n2. [ ] b\n"],
            'ordered under bullet' => ["- [ ] a\n  1. [x] n\n", "- [ ] a\n  1. [x] n\n"],
            'bullet under ordered' => ["1. [x] a\n   - [ ] n\n", "1. [x] a\n   - [ ] n\n"],
            'in a quote' => ["> 1. [x] a\n", "> 1. [x] a\n"],
            'no task' => ["1. a\n2. b\n", "1. a\n2. b\n"],
        ];
    }

    #[DataProvider('markdownCases')]
    public function testWritesInMarkdown(string $source, string $expected): void
    {
        self::assertSame($expected, self::md($source));
    }

    public function testReportsNoLossForTheBox(): void
    {
        self::assertSame([], (new MarkdownExporter())->export(Carve::parse("1. [x] a\n"))->codes());
    }

    public function testDrawsTheBoxAfterTheNumberInAnsi(): void
    {
        self::assertSame("1. ☑ a\n2. ☐ b\n", self::ansi("1. [x] a\n2. [ ] b\n"));
        self::assertSame("1. a\n", self::ansi("1. a\n"));
    }

    public function testLeavesPlainTextAsForABulletTask(): void
    {
        self::assertSame("1. a\n\n- c\n", (new PlainTextExporter())->export(Carve::parse("1. [x] a\n\n- [x] c\n"))->output);
    }
}
