<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class BomFenceTest extends TestCase
{
    public function testColumnsSkipTheInitialMarkButRangesCountItsBytes(): void
    {
        self::assertSame([], Carve::lint("\u{FEFF}```\nabc\n```\n"));
        $finding = Carve::lint("\u{FEFF}```\nabc\n  ```\n", Opts::of(['rules' => ['fence-closer-indented' => 'on']]))[0];
        self::assertSame('fence-closer-indented', $finding->code->value);
        self::assertSame(13, $finding->range?->startOffset);
        self::assertSame(16, $finding->range?->endOffset);
    }
}
