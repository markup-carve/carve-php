<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class SemanticNameFormTest extends TestCase
{
    public function testMigrationReportsAndFixesFormerNames(): void
    {
        $source = 'Press :kbd[Tab] and :abbr[HTML]{title="x"}.';
        $findings = array_values(array_filter(
            Carve::lint($source, Opts::of(['upgrade' => true])),
            static fn ($finding): bool => $finding->code->value === 'deprecated-semantic-name-form',
        ));
        self::assertSame([[6, 15], [20, 31]], array_map(
            static fn ($finding): array => [$finding->range?->startOffset, $finding->range?->endOffset],
            $findings,
        ));
        self::assertSame('Press [Tab]{kbd} and [HTML]{abbr}{title="x"}.', Fixer::fix($source, ['upgrade' => true]));
        self::assertSame($source, Fixer::fix($source, []));
    }

    public function testNestedNamesAndCitationException(): void
    {
        $source = ':kbd[:var[x]] :cite[doe] :Kbd[Tab] [Tab]{kbd}';
        $findings = array_values(array_filter(
            Carve::lint($source, Opts::of(['upgrade' => true])),
            static fn ($finding): bool => $finding->code->value === 'deprecated-semantic-name-form',
        ));
        self::assertCount(2, $findings);
        self::assertSame('[[x]{var}]{kbd} :cite[doe] :Kbd[Tab] [Tab]{kbd}', Fixer::fix($source, ['upgrade' => true]));
    }

    public function testFixPreservesAdjacentSyntax(): void
    {
        $cases = [
            ':kbd[x]{abbr}' => '[x]{kbd}{ABBR}',
            ':kbd[x]{kbd="v"}' => '[x]{kbd}{KBD="v"}',
            ':kbd[x]{.foo}{abbr title="z"}' => '[x]{kbd}{.foo}{ABBR title="z"}',
            ':kbd[^x]' => '[\^x]{kbd}',
            '^:kbd[x]' => '\^[x]{kbd}',
            '\^:kbd[x]' => '\^[x]{kbd}',
            ':kbd[^[x]]' => ':kbd[^[x]]',
            ':kbd[hi :abbr[^[n]]] :samp[z]' => ':kbd[hi :abbr[^[n]]] [z]{samp}',
            '[:kbd[x]][z] :abbr[y]' => '[:kbd[x]][z] [y]{abbr}',
            ':kbd[x]{}' => '[x]{kbd}\{}',
            ':kbd[x]{}{abbr}' => '[x]{kbd}\{}\{abbr}',
            ':kbd[x]{  }{abbr}' => '[x]{kbd}{  }{ABBR}',
            ':kbd[[x]:abbr[y]]' => '[\[x\][y]{abbr}]{kbd}',
            ':kbd[foo[x]:abbr[y]]' => '[foo\[x\][y]{abbr}]{kbd}',
            '[x]:abbr[y]' => '\[x\][y]{abbr}',
            'before [x]:abbr[y]' => 'before \[x\][y]{abbr}',
            '*[x]:abbr[y]*' => '*\[x\][y]{abbr}*',
            "# [x]:abbr[y]\n" => "# \\[x\\][y]{abbr}\n",
            "> [x]:abbr[y]\n" => "> \\[x\\][y]{abbr}\n",
        ];
        foreach ($cases as $source => $expected) {
            self::assertSame($expected, Fixer::fix($source, ['upgrade' => true]), $source);
        }
    }

    public function testCliUpgradeFixReportsAppliedForms(): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, "Press :kbd[Tab] and :abbr[HTML]{title=\"x\"}.\n");
        rewind($in);
        $status = Command::main(['fix', '--upgrade', '-'], $in, $out, $err);
        rewind($out);
        rewind($err);
        self::assertSame(0, $status);
        self::assertSame("Press [Tab]{kbd} and [HTML]{abbr}{title=\"x\"}.\n", stream_get_contents($out));
        self::assertStringContainsString('fixed deprecated-semantic-name-form 2', (string)stream_get_contents($err));
    }

    public function testAttributeQuoteAfterEscapedBackslashClosesBeforeSemanticKey(): void
    {
        $source = ':kbd[x]{title="x' . str_repeat('\\', 2) . '" abbr}';
        $expected = '[x]{kbd}{title="x' . str_repeat('\\', 2) . '" ABBR}';
        self::assertSame($expected, Fixer::fix($source, ['upgrade' => true]));
    }

    public function testDeepNestingAndLongAttributeChain(): void
    {
        $nested = str_repeat(':kbd[', 11) . 'x' . str_repeat(']', 11);
        $expected = str_repeat('[', 11) . 'x' . str_repeat(']{kbd}', 11);
        self::assertSame($expected, Fixer::fix($nested, ['upgrade' => true]));

        $attributes = str_repeat('{abbr}', 512);
        self::assertSame(
            '[x]{kbd}' . str_repeat('{ABBR}', 512),
            Fixer::fix(':kbd[x]' . $attributes, ['upgrade' => true]),
        );
    }

    public function testNameContentContainerAndSiblingVariants(): void
    {
        $names = ['abbr', 'time', 'kbd', 'samp', 'var', 'dfn'];
        $bodies = ['x', 'two words', 'é', '*x*', 'a_b', 'Tab', 'x-y'];
        $prefixes = ['', 'before ', '> ', '- '];
        $suffixes = ['', '.', '{title="a"}', ' after', ' :cite[key]', '{.class}'];
        $checked = 0;
        foreach ($names as $name) {
            foreach ($bodies as $body) {
                foreach ($prefixes as $prefix) {
                    foreach ($suffixes as $suffix) {
                        $source = $prefix . ':' . $name . '[' . $body . ']' . $suffix . "\n";
                        $expected = $prefix . '[' . $body . ']{' . $name . '}' . $suffix . "\n";
                        $findings = array_values(array_filter(
                            Carve::lint($source, Opts::of(['upgrade' => true])),
                            static fn ($finding): bool => $finding->code->value === 'deprecated-semantic-name-form',
                        ));
                        self::assertCount(1, $findings, $source);
                        self::assertSame(
                            strlen(':' . $name . '[' . $body . ']'),
                            $findings[0]->range?->endOffset - $findings[0]->range?->startOffset,
                            $source,
                        );
                        self::assertSame($expected, Fixer::fix($source, ['upgrade' => true]), $source);
                        $checked++;
                    }
                }
            }
        }
        self::assertSame(1008, $checked);
    }
}
