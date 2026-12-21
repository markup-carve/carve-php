<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\TestCase;

final class SnippetCrossReferenceTest extends TestCase
{
    public function testUnusedSnippetCanReferToALaterHeading(): void
    {
        $source = '{$a}: </#a>' . "\n= a";
        $code = static fn (Diagnostic $entry): string => $entry->code->value;
        self::assertSame(['unused-snippet'], array_map($code, Carve::lint($source)));
        self::assertSame(
            ['unused-snippet', 'broken-crossref'],
            array_map($code, Carve::lint(str_replace('</#a>', '</#A>', $source))),
        );
    }
}
