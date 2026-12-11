<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class Port7108Test extends TestCase
{
    /**
     * Port of carve-js 0.1.17 test/nested-footnote-lint-sites.test.ts.
     */
    public function testUnusedDuplicateFootnoteReportsOncePerKey(): void
    {
        $source = "- a\n\n[^f]: t\n[^f]: a\n";
        $found = array_map(
            static fn ($d): array => [$d->code->value, $d->range?->startOffset, $d->message],
            array_values(array_filter(
                Carve::lint($source),
                static fn ($d): bool => in_array($d->code->value, ['unused-footnote-definition', 'duplicate-footnote-definition'], true),
            )),
        );

        self::assertSame([
            ['unused-footnote-definition', 5, 'Footnote definition [^f] is never referenced, so it is omitted from the rendered document.'],
            ['duplicate-footnote-definition', 13, 'Duplicate footnote definition [^f] is ignored; the first definition for a label wins.'],
        ], $found);
    }

    public function testUsedDuplicateKeyHasNoUnusedFinding(): void
    {
        $source = "See [^f].\n\n[^f]: first\n[^f]: duplicate\n";
        $codes = array_map(static fn ($d): string => $d->code->value, Carve::lint($source));

        self::assertNotContains('unused-footnote-definition', $codes);
        self::assertSame(1, count(array_filter($codes, static fn (string $code): bool => $code === 'duplicate-footnote-definition')));
    }
}
