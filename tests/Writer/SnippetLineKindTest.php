<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class SnippetLineKindTest extends TestCase
{
    public function testDefinitionLeadReportsEveryBraceLineInItsParagraph(): void
    {
        $input = ' {$r}: B' . "\n" . '{er}: {{ $inner }}';
        $expected = '\{$r}: B' . "\n" . '\{er}: {{ $inner }}' . "\n";
        self::assertSame($expected, Writer::format($input));
        self::assertSame($expected, Writer::format($expected));
    }
}
