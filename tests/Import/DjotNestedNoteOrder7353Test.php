<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotNestedNoteOrder7353Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'REG-RS5214' => [
                "[^a]: a\n\n  [^m]: m\n\n   {.c}\n   [^n]: note\n\n   more\n\n  tail\n\nx[^n][^m][^a]\n",
                "[^a]: a\n\n  tail\n\n[^m]: m\n\n  more\n\n[^n]: note\n\nx[^n][^m][^a]\n",
            ],
            'preceding flow block' => [
                "lead\n\n[^a]: a\n\n  [^m]: m\n\n  tail\n\nend[^m][^a]\n",
                "lead\n\n[^a]: a\n\n  tail\n\n[^m]: m\n\nend[^m][^a]\n",
            ],
            'four nested definitions' => [
                "[^a]: a\n\n  [^m]: m\n\n    [^n]: n\n\n      [^p]: p\n\n  tail\n\nend[^p][^n][^m][^a]\n",
                "[^a]: a\n\n  tail\n\n[^m]: m\n\n[^n]: n\n\n[^p]: p\n\nend[^p][^n][^m][^a]\n",
            ],
            'note within a list in a note' => [
                "[^a]: a\n\n  - item\n    [^m]: m\n\n      [^n]: n\n\n  tail\n\nend[^n][^m][^a]\n",
                "[^a]: a\n\n  - item\n    [^m]: m\n\n  tail\n\n[^n]: n\n\nend[^n][^m][^a]\n\n[^m]: %%\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testNestedDefinitionsKeepAuthoredPlace(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        if (str_contains($input, '{.c}')) {
            self::assertSame(['import-attribute-dropped'], array_map(static fn ($d): string => $d->code->value, $result->diagnostics));
        }
    }
}
