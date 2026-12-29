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
            'comment' => ["+ + %%%\n    + x\n    %%%\n", "- - %%%\n    + x\n    %%%\n", 2],
            'code that opens in a later pass' => [
                "+ ```\n  a\n  ```\n+ ````\n  ```\n  + x\n  ````\n+ b\n",
                "- ```\n  a\n  ```\n- ````\n  ```\n  + x\n  ````\n- b\n",
                3,
            ],
            'nested items without code' => ["+ + a\n    + b\n  + c\n+ d\n", "- - a\n    - b\n  - c\n- d\n", 5],
            'text behind the mark' => ["+ a + b\n", "- a + b\n", 1],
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

    public function testManyBulletsTakeFewParses(): void
    {
        $start = hrtime(true);
        $fixed = Fixer::fix(str_repeat("+ a\n", 3000), ['rules' => ['djot-plus-bullet' => 'on']]);
        self::assertSame(str_repeat("- a\n", 3000), $fixed);
        // One parse for each bullet took minutes.
        self::assertLessThan(20.0, (hrtime(true) - $start) / 1e9);
    }
}
