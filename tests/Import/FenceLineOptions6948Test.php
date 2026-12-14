<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class FenceLineOptions6948Test extends TestCase
{
    public function testFixAndImportsMoveKnownOptions(): void
    {
        $input = "```js {1,3-5} showLineNumbers=42\na\n```\n";
        $expected = "{.line-numbers data-highlight=1,3-5 data-line-start=42}\n```js\na\n```\n";
        $counts = [];
        self::assertSame($expected, Fixer::fix($input, [], $counts));
        self::assertSame(['fence-title-syntax' => 1], $counts);
        foreach (['markdown', 'gfm'] as $from) {
            self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => $from]))->source);
        }
    }

    public function testExistingKeyAndUnknownSuffix(): void
    {
        $source = "{data-highlight=9}\n```js {1,3} showLineNumbers\na\n```\n";
        self::assertSame("{data-highlight=9 .line-numbers}\n```js\na\n```\n", Fixer::fix($source, []));
        $unknown = "```js title=unknown\na\n```\n";
        self::assertSame($unknown, Fixer::fix($unknown, []));
        $reversed = "```js {9999999999999999999999-9999999999999999999998}\na\n```\n";
        self::assertSame($reversed, Fixer::fix($reversed, []));
    }

    public function testListAndLanguagePrefixKeepTheirMeaning(): void
    {
        $list = "- ```js {1}\n  a\n  ```\n";
        self::assertSame("- {data-highlight=1}\n  ```js\n  a\n  ```\n", Fixer::fix($list, []));
        $nested = "- > ```js {1}\n  > a\n  > ```\n";
        self::assertSame("- > {data-highlight=1}\n  > ```js\n  > a\n  > ```\n", Fixer::fix($nested, []));
        $priorItem = "- {x=1}\n- ```js {1}\n  a\n  ```\n";
        self::assertSame("- {x=1}\n- {data-highlight=1}\n  ```js\n  a\n  ```\n", Fixer::fix($priorItem, []));
        $similarClass = "{.line-numbers-extra}\n```js showLineNumbers\na\n```\n";
        self::assertSame("{.line-numbers-extra .line-numbers}\n```js\na\n```\n", Fixer::fix($similarClass, []));
        $imported = Carve::importDocument("```language-js showLineNumbers\na\n```\n", ...Opts::import(['from' => 'markdown']));
        self::assertSame("{.line-numbers}\n```js\na\n```\n", $imported->source);
    }

    public function testOneThousandLanguageRangeStartContainerAndMergeVariants(): void
    {
        $checked = 0;
        foreach (['js', 'php', 'rust', 'ts', 'python'] as $language) {
            foreach (['{1}', '{1,3}', '{1-3}', '{1,3-5}', '{2-8}'] as $range) {
                foreach (['showLineNumbers', 'showLineNumbers=42', 'showLineNumbers{42}', ':line-numbers', ':line-numbers=42'] as $start) {
                    foreach (['', '> ', '> > ', '  '] as $prefix) {
                        foreach (['', "{data-highlight=9}\n"] as $existing) {
                            $input = ($existing === '' ? '' : $prefix . $existing)
                                . $prefix . "```$language $range $start\n" . $prefix . "a\n" . $prefix . "```\n";
                            $fixed = Fixer::fix($input, []);
                            self::assertStringNotContainsString("$range $start", $fixed);
                            self::assertSame($fixed, Fixer::fix($fixed, []));
                            $checked++;
                        }
                    }
                }
            }
        }
        self::assertSame(1000, $checked);
    }

    public function testFixKeepsTaskItemTitleAndValidWhitespaceDiagnostic(): void
    {
        $task = "- [ ] ```js {1}\n      a\n      ```\n";
        self::assertSame("- [ ] {data-highlight=1}\n      ```js\n      a\n      ```\n", Fixer::fix($task, []));
        foreach (['"hi"', '[foo]'] as $suffix) {
            $input = "```js $suffix {1}\na\n```\n";
            self::assertSame("{data-highlight=1}\n```js $suffix\na\n```\n", Fixer::fix($input, []));
        }
        $tab = "```js\t{1}\na\n```\n";
        self::assertSame($tab, Fixer::fix($tab, []));
    }

    public function testFixKeepsAttributeOwnershipAndAlphabeticLists(): void
    {
        self::assertSame("text\n\n{data-highlight=1}\n```js\na\n```\n", Fixer::fix("text\n```js {1}\na\n```\n", []));
        self::assertSame("text\n{x=1}\n\n{data-highlight=1}\n```js\na\n```\n", Fixer::fix("text\n{x=1}\n```js {1}\na\n```\n", []));
        self::assertSame("- {data-highlight=9}\n  ```js\n  a\n  ```\n", Fixer::fix("- {data-highlight=9}\n  ```js {1}\n  a\n  ```\n", []));
        self::assertSame("a. {data-highlight=1}\n   ```js\n   a\n   ```\n", Fixer::fix("a. ```js {1}\n   a\n   ```\n", []));
    }
}
