<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class BareTagRunTest extends TestCase
{
    public function testLongPrefixesKeepTheFirstTagAndItsEscape(): void
    {
        foreach (['x', 'é', '三'] as $letter) {
            $prefix = str_repeat($letter, 99996);
            $source = $prefix . '<x>';
            $finding = Carve::lint($source)[0];
            self::assertSame('bare-html-tag', $finding->code->value);
            self::assertSame(strlen($prefix), $finding->range?->startOffset);
            self::assertSame(strlen($source), $finding->range?->endOffset);
            $expected = $prefix . "\\<x>\n";
            self::assertSame($expected, Carve::format($source));
            self::assertSame($expected, Carve::format($expected));
        }
    }

    public function testCommentsStillHideTags(): void
    {
        $prefix = 'prose <!-- <hidden> --> and more ';
        $finding = Carve::lint($prefix . '<a> <b>')[1];
        self::assertSame('bare-html-tag', $finding->code->value);
        self::assertSame(strlen($prefix), $finding->range?->startOffset);
    }
}
