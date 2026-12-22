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
