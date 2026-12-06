<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports the carve-js tests of carve-js#5928: GitHub heading slugs (markup-carve/carve#7143), title attributes
 * (carve#7144), headerless alignment (carve#7146) and list alternation across flattened containers (carve#7147).
 */
final class MarkdownZeroOneShapesPortTest extends TestCase
{
    private static function md(string $source, bool $smart = true): string
    {
        return Carve::writeTo('markdown', Carve::parse($source), Opts::of($smart ? [] : ['smartTypography' => false]));
    }

    public function testHeadingSlugTicketInput(): void
    {
        self::assertSame("# It’s here\n\nSee [It’s here](#its-here).\n", self::md("# It's here\n\nSee </#It-s-here>.\n"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function slugs(): array
    {
        return [
            'punctuation' => ['Q&A: v1.2 (beta)', 'qa-v12-beta'],
            'ampersand' => ['Q&A', 'qa'],
            'autolink' => ['a <https://e.com> b', 'a-httpsecom-b'],
            'tab' => ["A\tB", 'ab'],
            'underscore' => ['snake_case word', 'snake_case-word'],
            'symbols' => ['C++ & C#', 'c--c'],
            'emoji shortcode' => ['emoji :smile: here', 'emoji--here'],
            'letters' => ['Ünïcödé Straße', 'ünïcödé-straße'],
            'two spaces' => ['a  b', 'a--b'],
        ];
    }

    #[DataProvider('slugs')]
    public function testHeadingSlug(string $heading, string $slug): void
    {
        foreach ([true, false] as $smart) {
            self::assertStringContainsString("[x](#$slug)", self::md("{#t}\n# $heading\n\n[x](#t)\n", $smart));
        }
    }

    public function testSlugsTheTextTheExportWrites(): void
    {
        self::assertStringContainsString("# a – b\n\n[x](#a--b)", self::md("{#t}\n# a -- b\n\n[x](#t)\n"));
        self::assertStringContainsString("# a -- b\n\n[x](#a----b)", self::md("{#t}\n# a -- b\n\n[x](#t)\n", false));
    }

    public function testNumbersRepeatedSlugs(): void
    {
        self::assertStringContainsString('[a](#qa) [b](#qa-1)', self::md("{#t}\n## Q&A\n\n{#u}\n## Q&A\n\n[a](#t) [b](#u)\n"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function titles(): array
    {
        return [
            'link and image' => ["[w](u){title=\"t\"} and ![a](i.png){title=\"t\"}\n", "[w](u \"t\") and ![a](i.png \"t\")\n"],
            'inside a mark' => ["{^a [w](u){title=\"t\"} b^}\n", "<sup>a [w](u \"t\") b</sup>\n"],
            'escaped quotes' => ["[w](u){title=\"a \\\"q\\\" b\"}\n", "[w](u \"a \\\"q\\\" b\")\n"],
            'inline title first' => ["[w](u \"inline\"){title=\"t\"}\n", "[w](u \"inline\")\n"],
        ];
    }

    #[DataProvider('titles')]
    public function testTitleAttribute(string $source, string $expected): void
    {
        self::assertSame($expected, self::md($source));
    }

    public function testDefinitionTitleFirst(): void
    {
        self::assertStringContainsString('"def"', self::md("[w][r]{title=\"t\"}\n\n[r]: u \"def\"\n"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function headerless(): array
    {
        return [
            'ticket input' => ["| a |{>} 9  |\n| b |{>} 10 |\n", "|  |  |\n| --- | ---: |\n| a | 9 |\n| b | 10 |\n"],
            'first cell per column' => ["|{<} a |\n|{>} b |\n", "|  |\n| :--- |\n| a |\n| b |\n"],
            'later row' => ["| a | b |\n|{~} c |{>} d |\n", "|  |  |\n| :---: | ---: |\n| a | b |\n| c | d |\n"],
            'header row in charge' => ["|= h |= i |\n|{>} a | 9 |\n", "| h | i |\n| --- | --- |\n| a | 9 |\n"],
        ];
    }

    #[DataProvider('headerless')]
    public function testHeaderlessAlignment(string $source, string $expected): void
    {
        self::assertSame($expected, self::md($source));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function alternation(): array
    {
        return [
            'ticket input' => ["::: note\n- a\n:::\n\n- b\n", "- a\n\n* b\n"],
            'ordered' => ["::: warning\n1. a\n:::\n\n1. b\n", "1. a\n\n1) b\n"],
            'description list' => [":: t\n: - a\n\n- b\n", "**t**\n\n- a\n\n* b\n"],
            'list before' => ["- a\n\n::: note\n- b\n:::\n", "- a\n\n* b\n"],
            'two containers' => ["::: note\n- a\n:::\n\n::: tip\n- b\n:::\n", "- a\n\n* b\n"],
            'paragraph between' => ["::: note\n- a\n\npara\n:::\n\n- b\n", "- a\n\npara\n\n- b\n"],
            'item content' => ["- x\n\n  ::: note\n  - a\n  :::\n\n  - b\n", "- x\n  - a\n  * b\n"],
        ];
    }

    #[DataProvider('alternation')]
    public function testListAlternation(string $source, string $expected): void
    {
        self::assertSame($expected, self::md($source));
    }
}
