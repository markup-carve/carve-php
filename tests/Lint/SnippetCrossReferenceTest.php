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

    public function testSnippetUsesTheHeadingIdAfterExpansion(): void
    {
        $source = '{$s}: Here' . "\n\n" . '{$t}: </#A>' . "\n\n" . '{{ $t }}' . "\n\n" . '# A {{ $s }}';
        $code = static fn (Diagnostic $entry): string => $entry->code->value;
        self::assertContains('broken-crossref', array_map($code, Carve::lint($source)));
        $corrected = str_replace('</#A>', '</#A-Here>', $source);
        self::assertNotContains('broken-crossref', array_map($code, Carve::lint($corrected)));
    }

    public function testVisibleParagraphDoesNotPromoteAnUnreachedHeadingWithTheSameId(): void
    {
        $source = '{$a}: </#x>' . "\n\n" . '{{ $a }}' . "\n\n{#x}\ntext\n\n[^a]: {#x}\n  # H\n";
        $code = static fn (Diagnostic $entry): string => $entry->code->value;
        self::assertContains('broken-crossref', array_map($code, Carve::lint($source)));
    }
}
