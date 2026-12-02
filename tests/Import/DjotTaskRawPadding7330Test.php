<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DjotTaskRawPadding7330Test extends TestCase
{
    public function testRawPayloadBehindTaskAndDescription(): void
    {
        $input = "- [ ] : ``` =html\n        <b>x</b>\n        ```\n\n        p\n";
        $expected = "- [ ] :: %%\n      : ```=html\n        <b>x</b>\n        ```\n\n        p\n";

        $result = Carve::importDocument($input, ['from' => 'djot']);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }

    public function testRawPayloadDirectlyBehindTask(): void
    {
        $input = "- [x] ``` =html\n      <b>x</b>\n      ```\n";
        $expected = "- [x] ```=html\n  <b>x</b>\n  ```\n";

        $result = Carve::importDocument($input, ['from' => 'djot']);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->codes());
    }
}
