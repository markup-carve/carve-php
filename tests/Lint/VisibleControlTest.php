<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class VisibleControlTest extends TestCase
{
    public function testVisibleTitleAndQuotedCode(): void
    {
        $this->assertSame([[11, 14]], $this->ranges("::: note \"x\u{2066}\"\nbody\n:::\n"));
        $this->assertSame([[9, 12]], $this->ranges("> ```\n> x\u{2066}\n> ```\n"));
    }

    public function testCodeTitleIsExcludedAndBodyUsesSourceOffsets(): void
    {
        $source = "> ```js \"a\u{202E}b\"\r\n> é\u{2066}\r\n> x\u{2069}\r\n> ```\r\n";
        $this->assertSame([[21, 24], [29, 32]], $this->ranges($source));
    }

    public function testOnlyBodyAndVisibleCaptionTextAreReported(): void
    {
        $source = "{#id}\n```js \"a\u{2066}\"\nx\u{2067}\n```\n%% y\u{2068}\n^ cap\u{2069}\n";
        $this->assertSame([[20, 23], [41, 44]], $this->ranges($source));
    }

    public function testMalformedBytesDoNotHideControlsOrShiftOffsets(): void
    {
        $source = "> ```\n> x\u{2066}\n> y\n> z\xFF\u{202E}\n> ```\n";
        $this->assertSame([[9, 12], [21, 24]], $this->ranges($source));
    }

    /**
     * @return list<array{int, int}>
     */
    private function ranges(string $source): array
    {
        $ranges = [];
        foreach (Carve::lint($source) as $finding) {
            if ($finding->code->value === 'bidi-control-in-source') {
                $this->assertNotNull($finding->range);
                $ranges[] = [$finding->range->startOffset, $finding->range->endOffset];
            }
        }

        return $ranges;
    }
}
