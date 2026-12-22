<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class SourceBoundariesTest extends TestCase
{
    public function testOuterCandidateEndsAtFirstParsedDelimiter(): void
    {
        foreach (['[]{a}', '[]{.c}', '[]{k="}"}', '[x](u(v)){a}'] as $inner) {
            $source = '[]{' . $inner;
            foreach (['', '}', '{b}}'] as $tail) {
                $this->assertSame([['inline-attribute-as-text', 2, strlen($source), '/children/0']], $this->entries($source . $tail));
            }
        }
        $this->assertSame([], $this->entries('[]{k="[]{a}"}'));
    }

    public function testClaimedContainersKeepSourceOwnership(): void
    {
        $this->assertSame([
            ['unclosed-container-fence', 8, 19, '/children/0/slots/tabs/0'],
            ['colon-fence-length-mismatch', 20, 23, '/children/0'],
        ], $this->entries(":::tabs\n::::tab \"a\"\n:::", 'carve.tabs'));
        $this->assertSame([
            ['unclosed-container-fence', 0, 15, '/children/0'],
            ['colon-fence-length-mismatch', 12, 15, '/children/0/slots/body/0'],
            ['unclosed-container-fence', 12, 15, '/children/0/slots/body/0'],
        ], $this->entries("::::details\n:::", 'carve.details'));
        $this->assertSame([], $this->entries("::::details\n:::\ntext\n:::\n::::", 'carve.details'));
        $this->assertSame([
            ['definition-in-container', 11, 15, '/children/0/slots/body/0'],
        ], $this->entries(":::details\n[k]: u\n:::", 'carve.details'));
    }

    /**
     * @return list<array{string, int|null, int|null, string|null}>
     */
    private function entries(string $source, ?string $extension = null): array
    {
        return array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->range?->startOffset, $d->range?->endOffset, $d->path],
            Carve::lint($source, $extension === null ? null : Opts::of(['extensions' => [$extension]])),
        );
    }
}
