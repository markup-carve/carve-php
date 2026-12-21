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

    public function testOnlyReachedFootnoteHeadingsResolve(): void
    {
        $code = static fn (Diagnostic $entry): string => $entry->code->value;
        $note = "\n\n[^a]: {#x}\n  # H\n";
        foreach (['</#x>', '{$a}: </#x>'] as $source) {
            self::assertContains('broken-crossref', array_map($code, Carve::lint($source . $note)));
            self::assertNotContains('broken-crossref', array_map($code, Carve::lint($source . "\n\nx[^a]" . $note)));
        }
    }
}
