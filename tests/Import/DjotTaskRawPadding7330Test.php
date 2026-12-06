<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotTaskRawPadding7330Test extends TestCase
{
    public function testRawPayloadBehindTaskAndDescription(): void
    {
        $input = "- [ ] : ``` =html\n        <b>x</b>\n        ```\n\n        p\n";
        $expected = "- [ ] :: %%\n      : ```=html\n        <b>x</b>\n        ```\n\n        p\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    public function testRawPayloadDirectlyBehindTask(): void
    {
        $input = "- [x] ``` =html\n      <b>x</b>\n      ```\n";
        $expected = "- [x] ```=html\n  <b>x</b>\n  ```\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    public function testRawPayloadBehindTaskQuote(): void
    {
        $input = "- [x] > ``` =html\n  >       <b>x</b>\n  > ```\n";
        $expected = "- [x] > ```=html\n  >   <b>x</b>\n  > ```\n";

        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function laterRawBlocks(): iterable
    {
        yield 'two authored spaces' => [
            "- [x] task\n\n  ``` =html\n    <b>x</b>\n  ```\n",
            "- [x] task\n\n  ```=html\n    <b>x</b>\n  ```\n",
        ];

        yield 'four authored spaces' => [
            "- [x] task\n\n  ``` =html\n      <b>x</b>\n  ```\n",
            "- [x] task\n\n  ```=html\n      <b>x</b>\n  ```\n",
        ];

        yield 'later description with authored spaces' => [
            "- [ ] task\n\n  : ``` =html\n      <b>x</b>\n      ```\n",
            "- [ ] task\n\n  :: %%\n  : ```=html\n      <b>x</b>\n    ```\n",
        ];
    }

    #[DataProvider('laterRawBlocks')]
    public function testLaterRawBlockKeepsAuthoredIndentation(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }
}
