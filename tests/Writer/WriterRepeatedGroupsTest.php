<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterRepeatedGroupsTest extends TestCase
{
    public function testRepeatedBracketGroupsKeepTheirOwnAuthoredForm(): void
    {
        $group = '\\[^[\\`[`[[^]\\[]][]\\[';
        $source = str_repeat($group . "\n\n", 240);
        $expected = rtrim($source, "\n") . "\n";

        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
    }
}
