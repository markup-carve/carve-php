<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Cli\Fixer;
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
}
