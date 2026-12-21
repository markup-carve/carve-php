<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class StampCommentPathTest extends TestCase
{
    public function testStampBelongsToTheLineCommentInsideTheQuote(): void
    {
        foreach (['', '> ', '> > '] as $prefix) {
            foreach (['9', 'bad'] as $value) {
                $source = $prefix . '%%carve-version:' . $value;
                $finding = Carve::lint($source)[0];
                self::assertSame('carve-version-unsupported', $finding->code->value);
                self::assertSame(str_repeat('/children/0', 1 + substr_count($prefix, '>')), $finding->path);
                self::assertSame(strlen($source) - strlen($value), $finding->range?->startOffset);
            }
        }
    }

    public function testAnInlineStampKeepsTheParagraphPath(): void
    {
        $finding = Carve::lint("> x\n> %%carve-version: 9.0\r\n")[0];
        self::assertSame('/children/0/children/0', $finding->path);
    }
}
