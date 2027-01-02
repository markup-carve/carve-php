<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\FenceTree;
use MarkupCarve\Carve\Cli\Fixer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FenceOptions8344Test extends TestCase
{
    public function testAttachedKeysAndItemContinuations(): void
    {
        self::assertSame(
            "{data-highlight=2}\n{.x .line-numbers}\n```js\na\nb\n```\n",
            Fixer::fix("{data-highlight=2}\n{.x}\n```js {1} showLineNumbers\na\nb\n```\n", []),
        );
        self::assertSame(
            ". {.line-numbers}\n  ```js\n  a\n  ```\n",
            Fixer::fix(". ```js showLineNumbers\n  a\n  ```\n", []),
        );
        self::assertSame(
            "> . {data-line-start=7}\n>   {.line-numbers}\n>   {.x data-highlight=2}\n>   ```js\n>   a\n>   ```\n",
            Fixer::fix("> . {data-line-start=7}\n>   {.line-numbers}\n>   {.x}\n>   ```js {2} showLineNumbers=3\n>   a\n>   ```\n", []),
        );
        self::assertSame(
            "{:en .line-numbers}\n```js\na\n```\n",
            Fixer::fix("{:en}\n```js showLineNumbers\na\n```\n", []),
        );
        self::assertSame(
            "{DATA-HIGHLIGHT=7}\n{data-highlight=9 .line-numbers}\n```js\na\n```\n",
            Fixer::fix("{DATA-HIGHLIGHT=7}\n{data-highlight=9}\n```js {1} showLineNumbers\na\n```\n", []),
        );
        self::assertSame(
            "{.x .line-numbers}\n%% {note}\n```js\na\n```\n",
            Fixer::fix("{.x}\n%% {note}\n```js showLineNumbers\na\n```\n", []),
        );
        self::assertSame(
            "{table}\n```csv showLineNumbers\na,b\n1,2\n```\n",
            Fixer::fix("{table}\n```csv showLineNumbers\na,b\n1,2\n```\n", []),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function places(): array
    {
        return [
            'a heading' => ["== Guide\n  ```js {1}\n  run()\n  ```\n", "== Guide\n\n  {data-highlight=1}\n  ```js\n  run()\n  ```\n"],
            'a heading in a quote' => [
                "> == Guide\n>   ```js {1}\n>   run()\n>   ```\n",
                "> == Guide\n>\n>   {data-highlight=1}\n>   ```js\n>   run()\n>   ```\n",
            ],
            'an abbreviation' => [
                "*[API]: Interface\n  ```js {1}\n  run()\n  ```\n\nUse the API.\n",
                "*[API]: Interface\n\n  {data-highlight=1}\n  ```js\n  run()\n  ```\n\nUse the API.\n",
            ],
            'a link definition' => [
                "[Guide][ref]\n\n[ref]: /a\n  ```js {1}\n  run()\n  ```\n",
                "[Guide][ref]\n\n[ref]: /a\n\n  {data-highlight=1}\n  ```js\n  run()\n  ```\n",
            ],
            'a line break of CRLF' => [
                "== Guide\r\n  ```js {1}\r\n  run()\r\n  ```\r\n",
                "== Guide\r\n\r\n  {data-highlight=1}\r\n  ```js\r\n  run()\r\n  ```\r\n",
            ],
            'item attributes' => [
                "-{.code} ```js {1}\n         run()\n         ```\n",
                "-{.code} {data-highlight=1}\n         ```js\n         run()\n         ```\n",
            ],
            'item attributes that hold a quote mark' => [
                "1.{title=\"a > b }\"} ```js {1}\n   run()\n   ```\n",
                "1.{title=\"a > b }\"} {data-highlight=1}\n                    ```js\n   run()\n   ```\n",
            ],
            'a task box' => [
                "- [!] ```js {1}\n      run()\n      ```\n",
                "- [!] {data-highlight=1}\n      ```js\n      run()\n      ```\n",
            ],
            'a task box with attributes' => [
                "1.{.a} [x] ```js {1}\n           run()\n           ```\n",
                "1.{.a} [x] {data-highlight=1}\n           ```js\n           run()\n           ```\n",
            ],
            'item attributes in single quotes' => [
                "-{title='a } b'} ```js {1}\n  run()\n  ```\n",
                "-{title='a } b'} {data-highlight=1}\n                 ```js\n  run()\n  ```\n",
            ],
            'a task box behind two spaces' => [
                "A.  [x] ```js {1}\n        run()\n        ```\n",
                "A.  [x] {data-highlight=1}\n        ```js\n        run()\n        ```\n",
            ],
            'a line of a nonbreaking space' => [
                "\u{a0}\n```js {1}\na\n```\n",
                "\u{a0}\n\n{data-highlight=1}\n```js\na\n```\n",
            ],
            'a byte order mark' => [
                "\u{feff}```js {1}\na\n```\n",
                "\u{feff}{data-highlight=1}\n```js\na\n```\n",
            ],
            'a blank line behind a byte order mark' => [
                "\u{feff}\n```js {1}\na\n```\n",
                "\u{feff}\n{data-highlight=1}\n```js\na\n```\n",
            ],
            'a tab in the attributes of an item' => [
                "-{title=\"a\tb\"} ```js {1}\n                run()\n                ```\n",
                "-{title=\"a\tb\"} {data-highlight=1}\n                ```js\n                run()\n                ```\n",
            ],
            'a footnote' => [
                "A[^n]\n\n[^n]: ```js {1}\n      run()\n      ```\n",
                "A[^n]\n\n[^n]: {data-highlight=1}\n      ```js\n      run()\n      ```\n",
            ],
        ];
    }

    #[DataProvider('places')]
    public function testTheMoveKeepsTheTree(string $source, string $fixed): void
    {
        self::assertSame($fixed, Fixer::fix($source, []));
        self::assertSame(self::tree($source), self::tree($fixed));
    }

    public function testEachFenceIsFixedOnItsOwn(): void
    {
        $good = "```js {1}\na\n```\n\n";
        $fixed = "{data-highlight=1}\n```js\na\n```\n\n";

        self::assertSame(
            $fixed . "== H\n\n  {data-highlight=2}\n  ```js\n  b\n  ```\n\n" . $fixed,
            Fixer::fix($good . "== H\n  ```js {2}\n  b\n  ```\n\n" . $good, []),
        );
    }

    #[TestWith([5])]
    #[TestWith([9])]
    public function testTheOtherRulesKeepTheirPasses(int $count): void
    {
        $counts = [];
        $fixed = Fixer::fix(
            str_repeat("+ + ```diff {1}\n    + added\n    ```\n\n", $count),
            ['rules' => ['djot-plus-bullet' => 'on']],
            $counts,
        );

        self::assertSame(str_repeat("- - {data-highlight=1}\n    ```diff\n    + added\n    ```\n\n", $count), $fixed);
        self::assertEquals(['djot-plus-bullet' => 2 * $count, 'fence-title-syntax' => $count], $counts);
    }

    public function testAnExampleInACodeBlockStaysBehindAPlusBullet(): void
    {
        self::assertSame(
            "- ````markdown\n  ```js {1}\n  a\n  ```\n  ````\n",
            Fixer::fix("+ ````markdown\n  ```js {1}\n  a\n  ```\n  ````\n", ['rules' => ['djot-plus-bullet' => 'on']]),
        );
    }

    public function testAMoveThatShortensTheSourceKeepsTheAbbreviations(): void
    {
        $source = '*[A]: ' . str_repeat('x', 100_000) . "\n\n" . str_repeat('A ', 10) . "A\n\n{data-highlight=1}\n```js {1}\na\n```\n";
        $source .= "\n%% " . str_repeat('y', 137_501 - strlen($source) - 5) . "\n";

        self::assertSame($source, Fixer::fix($source, []));
    }

    /**
     * The trees of a large list are already in memory, so a comparison has to get by without copies of them.
     */
    public function testTheComparisonOfALargeListTakesLittleMemory(): void
    {
        $before = new FenceTree(str_repeat("- a\n", 2000) . "\n```js {1}\na\n```\n");
        $after = new FenceTree(str_repeat("- a\n", 2000) . "\n{data-highlight=1}\n```js\na\n```\n");
        memory_reset_peak_usage();
        $held = memory_get_usage();

        self::assertSame([], $before->differences($after, [8001 => ['data-highlight=1']]));
        self::assertSame([[8001, 8031, ['data-highlight=1']]], $after->codeBlocks());
        self::assertLessThan(1_048_576, memory_get_peak_usage() - $held);
    }

    public function testABlockThatTurnsIntoAnotherDiffersInItsOwnRange(): void
    {
        $before = new FenceTree("- a\n\nb\n");

        self::assertSame([[0, 3]], $before->differences(new FenceTree("a\n\nb\n"), []));
    }

    /**
     * The tree without places and without the attributes of its code blocks.
     */
    private static function tree(string $source): mixed
    {
        $strip = static function (mixed $value) use (&$strip): mixed {
            if (!is_array($value)) {
                return $value;
            }
            unset($value['pos'], $value['srcByteLength']);
            if (($value['type'] ?? null) === 'code_block') {
                unset($value['attrs']);
            }

            return array_map($strip, $value);
        };

        return $strip(json_decode(Carve::encodeTree(Carve::parse($source)), true));
    }
}
