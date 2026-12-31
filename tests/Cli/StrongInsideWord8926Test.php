<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A bare star next to a word character is text (C2-I-047, C2-I-048), so the fix writes the braced form there, which has no
 * condition on the characters around it (C2-I-055). Where neither form makes the span, the source stays and is still
 * reported, and every other fix is made (C2-T-049).
 */
final class StrongInsideWord8926Test extends TestCase
{
    /**
     * @var string
     */
    private const STRONG = 'markdown-strong-double-star';

    /**
     * @return array<string, array{string, string, int, int}> The source, the fixed source, the strong fixes and the findings left.
     */
    public static function sources(): array
    {
        return [
            'before a word character' => ["**car**s and **bus**\n", "{*car*}s and *bus*\n", 2, 0],
            'inside a word' => ["foo**bar**baz\n", "foo{*bar*}baz\n", 1, 0],
            'at the end of a word' => ["foo**bar** baz\n", "foo{*bar*} baz\n", 1, 0],
            'at the start of a word' => ["foo **bar**baz\n", "foo {*bar*}baz\n", 1, 0],
            'between digits' => ["1**2**3\n", "1{*2*}3\n", 1, 0],
            'between non-ASCII letters' => ["é**x**é 日**本**語\n", "é{*x*}é 日{*本*}語\n", 2, 0],
            'beside a fix' => ["**a** foo**b**c **d**\n", "*a* foo{*b*}c *d*\n", 3, 0],
            'several beside fixes' => ["x**a** **b** y**c**z **d**\n**e**\n", "x{*a*} *b* y{*c*}z *d*\n*e*\n", 5, 0],
            'with attributes' => ["x**a**{.b} **c**{.d}\n", "x{*a*}{.b} *c*{.d}\n", 2, 0],
            'a comment behind the marks' => ["**a!**{%c%}b**c**d* e*\n", "{*a!*}{%c%}b{*c*}d* e*\n", 2, 0],
            'around another fix' => ["foo**a ~~b~~**c\n", "foo{*a {~b~}*}c\n", 1, 0],
            'inside another fix' => ["~~x**b**y~~ **c**\n", "{~x{*b*}y~} *c*\n", 2, 0],
            'next to punctuation' => ["(**a**) -**b**- _**c**_\n", "(*a*) -*b*- _*c*_\n", 3, 0],
            'next to a strike' => ["~~a~~**b**~~c~~\n", "{~a~}*b*{~c~}\n", 1, 0],
            'next to a code span' => ["`x`**a**`y`\n", "`x`*a*`y`\n", 1, 0],
            'in a list, a quote and a table' => [
                "- a**b**c\n- **d**\n\n> e**f**\n> **g**\n\n| h**i** | **j** |\n",
                "- a{*b*}c\n- *d*\n\n> e{*f*}\n> *g*\n\n| h{*i*} | *j* |\n",
                6,
                0,
            ],
            'an open star would close at it' => ["*x y-**(b)** **c**\n", "*x y-{*(b)*} *c*\n", 2, 0],
            'neither form before a combining mark' => ["**\u{301}a** **b**\n", "**\u{301}a** *b*\n", 1, 1],
            'neither form in a word' => ["x**\u{301}a**y z**b**\n", "x**\u{301}a**y z{*b*}\n", 1, 1],
        ];
    }

    #[DataProvider('sources')]
    public function testTheFixWritesTheFormThatMakesStrong(string $source, string $fixed, int $fixes, int $left): void
    {
        $counts = [];
        self::assertSame($fixed, Fixer::fix($source, [], $counts));
        self::assertSame($fixes, $counts[self::STRONG] ?? 0);
        $codes = array_map(static fn (Diagnostic $entry): string => $entry->code->value, Carve::lint($fixed));
        self::assertSame($left, count(array_keys($codes, self::STRONG, true)));
        self::assertSame($fixed, Fixer::fix($fixed, []));
    }

    public function testABracedStrikeInsideAWordIsStillFixed(): void
    {
        self::assertSame("foo{~bar~}baz\n", Fixer::fix("foo~~bar~~baz\n", []));
    }

    public function testManyMarksInsideWordsTakeFewAttempts(): void
    {
        $source = str_repeat("a**b**c **d**\n\n", 300);
        self::assertSame(str_repeat("a{*b*}c *d*\n\n", 300), Fixer::fix($source, []));
    }

    public function testAnOpenStarBeforeManyMarksTakesFewAttempts(): void
    {
        $source = '*x' . str_repeat(' -**(b)**', 300) . " **c**\n";
        self::assertSame('*x' . str_repeat(' -{*(b)*}', 300) . " *c*\n", Fixer::fix($source, []));
    }

    public function testManyMarksThatFailInBothFormsTakeFewAttempts(): void
    {
        $source = str_repeat("**\u{301}a** x**b**\n\n", 300);
        self::assertSame(str_repeat("**\u{301}a** x{*b*}\n\n", 300), Fixer::fix($source, []));
    }

    public function testTheOtherRuleThatWritesABareMarkUsesTheBracedFormToo(): void
    {
        $options = ['rules' => ['djot-emphasis-underscore' => 'on']];
        self::assertSame("/{/a/}/ /b/\n", Fixer::fix("/_a_/ _b_\n", $options));
        self::assertSame("_\u{301}a_ /b/\n", Fixer::fix("_\u{301}a_ _b_\n", $options));
    }
}
