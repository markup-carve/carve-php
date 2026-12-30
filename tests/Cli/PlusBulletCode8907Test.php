<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Fixer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlusBulletCode8907Test extends TestCase
{
    /**
     * @return array<string, array{string, string, int}>
     */
    public static function sources(): array
    {
        $deep = str_repeat(' ', 24);

        return [
            'code in two marks' => ["+ + ```diff\n    + added\n    ```\n", "- - ```diff\n    + added\n    ```\n", 2],
            'code in one mark' => ["+ ```\n  + x\n  ```\n+ b\n", "- ```\n  + x\n  ```\n- b\n", 2],
            'code on a later line' => ["+ a\n\n  + ````\n    + x\n    ````\n  + b\n", "- a\n\n  - ````\n    + x\n    ````\n  - b\n", 3],
            'dash between the marks' => ["+ - + ```\n      + x\n      ```\n", "- - - ```\n      + x\n      ```\n", 2],
            'quote between the marks' => ["+ > + ```\n  >   + x\n  >   ```\n", "- > - ```\n  >   + x\n  >   ```\n", 2],
            'number and task between the marks' => [
                "+ [ ] 1. + ```\n           + x\n           ```\n",
                "- [ ] 1. - ```\n           + x\n           ```\n",
                2,
            ],
            'more marks than passes' => [
                str_repeat('+ ', 12) . "```\n{$deep}+ x\n{$deep}```\n",
                str_repeat('- ', 12) . "```\n{$deep}+ x\n{$deep}```\n",
                12,
            ],
            'comment' => ["+ - %%%\n    + x\n    %%%\n+ b\n", "- - %%%\n    + x\n    %%%\n- b\n", 2],
            'table rows' => [
                "+ + | a |\n    + b |\n    + c |\n  + | d |\n    + e |\n+ f |\n",
                "- - | a |\n    + b |\n    + c |\n  - | d |\n    + e |\n- f |\n",
                4,
            ],
            'table row with CRLF' => ["+ + | a |\r\n    + b |\r\n+ z\r\n", "- - | a |\r\n    + b |\r\n- z\r\n", 3],
            'table row in a task' => ["+ [ ] | h |\n  + b |\n", "- [ ] | h |\n  + b |\n", 1],
            'table row behind a tab' => ["+ | a |\n\t+ x |\n", "- | a |\n\t+ x |\n", 1],
            'table row behind a line comment' => ["+ | a |\n  %% c\n  + x |\n", "- | a |\n  %% c\n  + x |\n", 1],
            'Markdown table in an item' => ["+ | a |\n  |---|\n  | b |\n+ c\n", "- | a |\n  |---|\n  | b |\n- c\n", 2],
            'comment behind a mark that is not reported' => ["+ a\n\n+ %%%\n  + x\n", "- a\n\n+ %%%\n  + x\n", 1],
            'comment behind the second mark' => ["+ + %%%\n    + x\n    %%%\n", "- + %%%\n    + x\n    %%%\n", 1],
            'code that opens in a later pass' => [
                "+ ```\n  a\n  ```\n+ ````\n  ```\n  + x\n  ````\n+ b\n",
                "- ```\n  a\n  ```\n- ````\n  ```\n  + x\n  ````\n- b\n",
                3,
            ],
            'nested items without code' => ["+ + a\n    + b\n  + c\n+ d\n", "- - a\n    - b\n  - c\n- d\n", 5],
            'text behind the mark' => ["+ a + b\n", "- a + b\n", 1],
            'unclosed code beside other items' => ["+ a\n\nT\n\n+ ```\n  + x\n", "- a\n\nT\n\n+ ```\n  + x\n", 1],
            'unclosed comment beside another item' => ["+ a\n+ %%%\n", "- a\n+ %%%\n", 1],
            'mark with two new findings' => ["  + a\n+ %%%\n", "  - a\n+ %%%\n", 1],
            'mark that adds a finding' => ["+ # h\n   + z\n  + b\n+ c\n", "- # h\n   - z\n  + b\n- c\n", 3],
            'line of a paragraph' => ["+ a\n\nT\n+ b\n", "- a\n\nT\n+ b\n", 1],
        ];
    }

    #[DataProvider('sources')]
    public function testOnlyMarksThatOpenAnItemAreFixed(string $source, string $fixed, int $count): void
    {
        $counts = [];
        self::assertSame($fixed, Fixer::fix($source, ['rules' => ['djot-plus-bullet' => 'on']], $counts));
        self::assertSame(['djot-plus-bullet' => $count], $counts);
    }

    public function testAnotherFixLeavesTheNewCodeAlone(): void
    {
        $counts = [];
        self::assertSame(
            "- *a*\n- ```\n  **x** ~~y~~\n  ```\n",
            Fixer::fix("+ **a**\n+ ```\n  **x** ~~y~~\n  ```\n", ['rules' => ['djot-plus-bullet' => 'on']], $counts),
        );
        self::assertSame(['djot-plus-bullet' => 2, 'markdown-strong-double-star' => 1], $counts);
    }

    public function testARowBehindACommentInATableStays(): void
    {
        foreach (["| a |\n%% c\n+ b |\n", "> | a |\n> %% c\n> %% d\n> + b |\n", "- | a |\n  %% c\n  + b |\n"] as $table) {
            self::assertSame("- x\n\nT\n\n" . $table, Fixer::fix("+ x\n\nT\n\n" . $table, ['rules' => ['djot-plus-bullet' => 'on']]));
        }
    }

    public function testALineInACodeSpanOrInlineCommentStays(): void
    {
        $spans = "- run `git add\n  + git commit` now\n\nT\n\n1. see {% a\n   + b %} c\n\nT\n\n+ %% c\n";
        $source = "+ x\n\nT\n\n" . $spans;
        self::assertSame("- x\n\nT\n\n" . $spans, Fixer::fix($source, ['rules' => ['djot-plus-bullet' => 'on']]));

        // The same span, hidden at first by the fence above it.
        $code = "```\n  a\n  ```\n\n";
        $source = '+ ' . $code . $spans . "\n+ " . $code;
        self::assertSame('- ' . $code . $spans . "\n- " . $code, Fixer::fix($source, ['rules' => ['djot-plus-bullet' => 'on']]));
    }

    public function testAHiddenLineStaysInACodeSpanThatAKeptMarkOpens(): void
    {
        $rest = "T\n\n+ + ```git add\n+ git commit``` now\n";
        $code = "```\n  a\n  ```\n\n";
        $fixed = Fixer::fix('+ ' . $code . $rest, ['rules' => ['djot-plus-bullet' => 'on']]);
        self::assertStringContainsString("```git add\n+ git commit``` now\n", $fixed);
    }

    public function testAMarkThatStaysHoldsBackNoOtherRule(): void
    {
        self::assertSame(
            "*y*\n\n  - a\n  - *q*\n- b\n- c\n\n*z*\n",
            Fixer::fix("**y**\n\n  + a\n  + **q**\n+ b\n- c\n\n**z**\n", ['rules' => ['djot-plus-bullet' => 'on']]),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fences(): array
    {
        return [
            'item' => ["+ ```\n  + x\n  ```\n"],
            'blank line between' => ["+ ```\n  + x\n  ```\n\n"],
            'text between' => ["+ ```\n  + x\n  ```\n\npara\n\n"],
            'paragraph in the item' => ["+ ```\n  + x\n  ```\n  text\n"],
            'comment' => ["+ - %%%\n    + x\n    %%%\n"],
            'line comment between' => ["+ ```\n  a\n  ```\n%% c\n"],
            'heading item between' => ["+ ```\n  a\n  ```\n+ # h\n"],
            'table item between' => ["+ | a |\n+ ```\n  a\n  ```\n"],
            'quote' => ["> + ```\n>   a\n>   ```\n>\n"],
            'div line between' => ["+ ```\n  a\n  ```\n:::\n"],
            'heading between' => ["+ ```\n  a\n  ```\n\n# h\n"],
            'nested' => ["+ a\n  + ```\n    + x\n    ```\n"],
        ];
    }

    #[DataProvider('fences')]
    public function testAFenceDoesNotHideTheBulletsBelowIt(string $item): void
    {
        $fixed = (string)preg_replace('/^([> ]*)\+(?! x)/m', '$1-', $item);
        $start = hrtime(true);
        self::assertSame(str_repeat($fixed, 300), Fixer::fix(str_repeat($item, 300), ['rules' => ['djot-plus-bullet' => 'on']]));
        self::assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }

    public function testABulletBehindATableRowOrInCodeIsNoCandidate(): void
    {
        $rest = "\n| a |\n+ b |\n\n```\n+ c\n```\n";
        self::assertSame("- x\n" . $rest, Fixer::fix("+ x\n" . $rest, ['rules' => ['djot-plus-bullet' => 'on']]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function linesBelowAFence(): array
    {
        return [
            'line with a control comment above' => ["%% carve-lint-disable-next-line djot-plus-bullet\n+ keep\n"],
            'lines with the rule off' => ["%% carve-lint-disable djot-plus-bullet\n\n+ keep\n+ keep\n"],
            'lines with every rule off' => ["%% carve-lint-disable\n\n+ keep\n"],
            'line of a heading' => ["- # title\n    + more\n"],
            'lines of a heading' => ["- # title\n   + more\n   + again\n"],
            'line of a heading behind a comment' => ["- # title\n  %% c\n    + more\n"],
            'line of a heading in a quote' => ["> - # title\n>     + more\n"],
            'marks on a line of a heading' => ["- # h\n    + + z\n"],
            'line of a caption' => ["- ![a](b.png)\n  ^ cap\n    + more\n"],
            'line of a table caption' => ["- | a |\n  ^ cap\n    + more\n"],
        ];
    }

    #[DataProvider('linesBelowAFence')]
    public function testAHiddenLineThatNoFindingReportsStays(string $rest): void
    {
        foreach (["+ x\n\n", "+ ```\n  a\n  ```\n\n"] as $item) {
            $fixed = Fixer::fix($item . $rest, ['rules' => ['djot-plus-bullet' => 'on']]);
            self::assertSame('-' . substr($item, 1) . $rest, $fixed);
        }
    }

    public function testAHiddenBulletBehindABlankLineBelowAHeadingIsFixed(): void
    {
        $source = "+ ```\n  a\n  ```\n\n> # t\n>\n> + b\n";
        self::assertSame(strtr($source, '+', '-'), Fixer::fix($source, ['rules' => ['djot-plus-bullet' => 'on']]));
    }

    public function testManyNestedTableRowsStay(): void
    {
        $rows = '';
        for ($depth = 1; $depth <= 30; $depth++) {
            $rows .= str_repeat('  ', $depth) . "+ b |\n";
        }
        self::assertSame("- | a |\n" . $rows, Fixer::fix("+ | a |\n" . $rows, ['rules' => ['djot-plus-bullet' => 'on']]));
    }

    public function testDeepTableRowsHoldBackNoLaterBullet(): void
    {
        $rows = '';
        for ($depth = 1; $depth <= 14; $depth++) {
            $rows .= str_repeat('  ', $depth) . "+ b |\n";
        }
        $source = str_repeat("+ | a |\n" . $rows . "\nT\n\n", 12);
        $fixed = str_repeat("- | a |\n" . $rows . "\nT\n\n", 12);
        self::assertSame($fixed . "- x\n", Fixer::fix($source . "+ x\n", ['rules' => ['djot-plus-bullet' => 'on']]));
    }

    public function testAControlOfAnotherRuleHoldsBackNoBullet(): void
    {
        $item = "+ ```\n  a\n  ```\n\n";
        foreach (["Use the carve-lint-disable comment.\n\n", "%% carve-lint-disable heading-skip\n\n"] as $text) {
            $fixed = Fixer::fix($text . str_repeat($item, 120), ['rules' => ['djot-plus-bullet' => 'on']]);
            self::assertSame($text . str_repeat(strtr($item, '+', '-'), 120), $fixed);
        }
    }

    public function testManyBulletsTakeFewParses(): void
    {
        $start = hrtime(true);
        $fixed = Fixer::fix(str_repeat("+ a\n", 3000), ['rules' => ['djot-plus-bullet' => 'on']]);
        self::assertSame(str_repeat("- a\n", 3000), $fixed);
        // One parse for each bullet took minutes.
        self::assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }
}
