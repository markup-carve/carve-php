<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Port of carve-php 0.1.18 tests/TestCase/Lint/PlatformAutolinkLintTest.php, testBattery and
 * testReadingsThatMatchTheReferenceEngine (carve#7084, #7085, #7086), as carve-js lint/platform-autolink-0.1-port.test.mjs
 * ports it. Its `tilde fence` row is left out: `~~~` opens no code block in 0.2, so the lines are a paragraph.
 */
final class PlatformAutolink01PortTest extends TestCase
{
    /**
     * @var string
     */
    private const M = 'platform-mention-token';

    /**
     * @var string
     */
    private const I = 'platform-issue-reference';

    /**
     * @return array<string, array{0: string, 1: array<array{0: string, 1: int, 2: int, 3: string}>}>
     */
    public static function rows(): array
    {
        return [
            'email prose' => ["Write to user@example.com today.\n", []],
            'types package' => ["Install @types/node now.\n", [[self::M, 1, 9, '@types']]],
            'param annotation' => ["The @param annotation.\n", [[self::M, 1, 5, '@param']]],
            'daily shortcut' => ["The @daily shortcut.\n", [[self::M, 1, 5, '@daily']]],
            'issue number' => ["See #42 now.\n", [[self::I, 1, 5, '#42']]],
            'issue in parens' => ["See (#123) now.\n", [[self::I, 1, 6, '#123']]],
            'selector' => ["The #a1 selector.\n", []],
            'release tag' => ["The #release-1.0 tag.\n", []],
            'markdown heading' => ["## 2 things\n", []],
            'inline code is scanned' => ["Use `@param` and `#42` here.\n", [[self::M, 1, 6, '@param'], [self::I, 1, 19, '#42']]],
            'plain code fence' => ["```\n@param and #42\n```\n", []],
            'raw code fence' => ["```=html\n@param and #42\n```\n", []],
            'frontmatter' => ["---\nauthor: @mark\nissue: #42\n---\n\nBody.\n", []],
            'link reference definition' => ["[a]: https://e.com/@mark/#42\n\nSee [a].\n", []],
            'abbreviation definition' => ["*[HTML]: @mark and #42\n\nHTML here.\n", []],
            'link destination' => ["See [x](https://e.com/@mark/#42) now.\n", []],
            'bare url' => ["See https://e.com/#99 now.\n", []],
            'link label' => ["See [@param](https://e.com) now.\n", [[self::M, 1, 6, '@param']]],
            'bare close-paren text' => ["See ](#123) now.\n", [[self::I, 1, 7, '#123']]],
            'line comment' => ["%% @param and #42\n\nBody.\n", []],
            'both tokens' => ["Both @param and #42 here.\n", [[self::M, 1, 6, '@param'], [self::I, 1, 17, '#42']]],
            'double at' => ["Email a@@b now.\n", []],
            'path segment' => ["Path a/#42 here.\n", []],
            'double hash' => ["Tag ##42 here.\n", []],
            'dotted mention' => ["The @a.b.c name.\n", [[self::M, 1, 5, '@a.b.c']]],
            'mention before period' => ["End with @mark.\n", [[self::M, 1, 10, '@mark']]],
            'issue with suffix' => ["See #42-x now.\n", []],
            'underscore mention' => ["The @_x tag.\n", [[self::M, 1, 5, '@_x']]],
            'digit mention' => ["The @1x tag.\n", [[self::M, 1, 5, '@1x']]],
            'unreferenced footnote' => ["Body.\n\n[^n]: About @param and #42\n", []],
            'referenced footnote' => [
                "Body[^n] text.\n\n[^n]: About @param and #42\n",
                [[self::M, 3, 13, '@param'], [self::I, 3, 24, '#42']],
            ],
            'caption before fence' => [
                "^ Caption with @param and #42\n\n```\ncode\n```\n",
                [[self::M, 1, 16, '@param'], [self::I, 1, 27, '#42']],
            ],
            'caption after fence' => [
                "```\ncode\n```\n\n^ Caption with @param and #42\n",
                [[self::M, 5, 16, '@param'], [self::I, 5, 27, '#42']],
            ],
            'quoted fence' => ["> ```\n> @param and #42\n> ```\n", []],
            'list fence' => ["- ```\n  @param and #42\n  ```\n", []],
            'heading content' => ["# About @param and #42\n", [[self::M, 1, 9, '@param'], [self::I, 1, 20, '#42']]],
            'table cells' => ["| a | b |\n|---|---|\n| @param | #42 |\n", [[self::M, 3, 3, '@param'], [self::I, 3, 12, '#42']]],
            'email autolink' => ["Mail <mark@example.com> now.\n", []],
            'url autolink' => ["See <https://e.com/#99> now.\n", []],
            'escaped mention' => ["Use \\@param here.\n", [[self::M, 1, 6, '@param']]],
            'escaped issue' => ["Use \\#42 here.\n", [[self::I, 1, 6, '#42']]],
            'unreferenced footnote continuation' => ["Body.\n\n[^n]: First @param line\n    second #42 line\n", []],
            'referenced footnote continuation' => [
                "Body[^n].\n\n[^n]: First @param line\n    second #42 line\n",
                [[self::M, 3, 13, '@param'], [self::I, 4, 12, '#42']],
            ],
            'different referenced footnote' => ["Body[^m].\n\n[^n]: About @param\n\n[^m]: ok\n", []],
            'indented link reference definition' => ["  [a]: https://e.com/@mark\n\nSee [a].\n", []],
            'comment fence' => ["%%%\n@param and #42\n%%%\n\nBody.\n", []],
            'after frontmatter' => ["---\ntitle: x\n---\n\nSee @param now.\n", [[self::M, 5, 5, '@param']]],
            'late thematic break' => ["Body.\n\n---\nauthor: @mark\n---\n", [[self::M, 4, 9, '@mark']]],
            'unclosed fence' => ["```\n@param and #42\n", []],
            'fence with language' => ["``` php\n@param\n```\n", []],
            'div is scanned' => ["::: note\n@param and #42\n:::\n", [[self::M, 2, 1, '@param'], [self::I, 2, 12, '#42']]],
            'mention starts' => ["@param starts.\n", [[self::M, 1, 1, '@param']]],
            'issue starts' => ["#42 starts.\n", [[self::I, 1, 1, '#42']]],
            'bare URL query holds an at-word' => ["See https://e.com/x?u=@mark now.\n", []],
            'bare URL query holds a hash-number' => ["See https://e.com/x?a=1&b=#42 now.\n", []],
            'bare URL path holds an at-word after a colon' => ["See https://e.com/x:@mark now.\n", []],
            'link destination query holds an at-word' => ["See [x](https://e.com/y?u=@mark) now.\n", []],
            'relative destination holds an at-word' => ["See [x](/y?u=@mark) now.\n", []],
            'relative destination holds a hash-number' => ["See [x](/y?a=1&b=#42) now.\n", []],
            'a destination inside a code span is masked' => ["Use `[x](#42)` here.\n", []],
            'an abbreviation definition in a blockquote is read' => ["> *[HTML]: @mark\n", [[self::M, 1, 12, '@mark']]],
            'an abbreviation definition at column 0 is not' => ["*[HTML]: @mark\n", []],
        ];
    }

    /**
     * C2-W-109.
     *
     * @param string $source
     * @param array<array{0: string, 1: int, 2: int, 3: string}> $expected
     *
     * @return void
     */
    #[DataProvider('rows')]
    public function testBattery(string $source, array $expected): void
    {
        self::assertSame($expected, self::summarize($source));
    }

    /**
     * C2-W-109: a token is read across the nodes the parse split it into.
     *
     * @return void
     */
    public function testTokensAcrossNodeEdges(): void
    {
        self::assertSame([], self::summarize("A b@@c, x/#1, ##2 and #3-x.\n"));
        self::assertSame([[self::M, 1, 6, '@a'], [self::I, 1, 17, '#4']], self::summarize("See *@a*.b and `#4`.\n"));
        self::assertSame(
            [[self::M, 1, 31, '@c'], [self::I, 1, 38, '#6']],
            self::summarize("Go https://e.com/@a?b=#5 then @c and #6.\n"),
        );
        self::assertSame([[self::M, 1, 13, '@d.e'], [self::M, 1, 19, '@f-']], self::summarize("#7/ #8# #9_ @d.e. @f-\n"));
    }

    /**
     * C2-B-218: a malformed byte inside a bare URL keeps the URL masked, as carve-js reads it as U+FFFD; a Unicode
     * space ends it.
     *
     * @return void
     */
    public function testBareUrlBytes(): void
    {
        self::assertSame([], self::summarize("See https://e.com/\xFF#42 now.\n"));
        self::assertSame([[self::I, 1, 21, '#42']], self::summarize("See https://e.com\u{3000}#42 now.\n"));
        self::assertSame([], self::summarize("See https://e.com/\u{00E9}#42 now.\n"));
    }

    /**
     * C2-W-109: each rule switches off by itself.
     *
     * @return void
     */
    public function testEachRuleSwitchesOff(): void
    {
        $codes = static function (array $rules): array {
            $out = [];
            foreach (Carve::lint("`@a` and `#1`\n", Opts::of(['platforms' => ['github'], 'rules' => $rules])) as $diagnostic) {
                $out[] = $diagnostic->code->value;
            }

            return $out;
        };
        self::assertSame([self::I], $codes([self::M => 'off']));
        self::assertSame([self::M], $codes([self::I => 'off']));
    }

    /**
     * @param string $source
     *
     * @return array<array{0: string, 1: int, 2: int, 3: string}>
     */
    private static function summarize(string $source): array
    {
        $starts = [0];
        for ($at = strpos($source, "\n"); $at !== false; $at = strpos($source, "\n", $at + 1)) {
            $starts[] = $at + 1;
        }
        $out = [];
        foreach (Carve::lint($source, Opts::of(['platforms' => ['github']])) as $diagnostic) {
            if (!str_starts_with($diagnostic->code->value, 'platform-')) {
                continue;
            }
            $start = $diagnostic->range?->startOffset;
            $line = 0;
            foreach ($starts as $index => $offset) {
                if ($offset <= $start) {
                    $line = $index;
                }
            }
            $text = substr($source, $start, $diagnostic->range?->endOffset - $start);
            $out[] = [$diagnostic->code->value, $line + 1, $start - $starts[$line] + 1, $text];
        }

        return $out;
    }
}
