<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-js#5833: ports the 0.1.17 test `test/djot-note-metadata.test.ts`, as carve-js
 * `import/test/djot-note-attributes-5833.test.ts` does. The Djot library drops the attributes of a footnote definition
 * before HTML exists; the import reports the loss at the attribute line, as 0.1 reported
 * `djot-footnote-definition-attributes-dropped` at `line:3`.
 */
final class DjotNoteAttributes5833Test extends TestCase
{
    public function testReportsTheDroppedAttributeOfTheReproductionAtItsLine(): void
    {
        $result = Carve::importDocument("[^m]: m\n\n {.c}\n [^n]: note\n\n more\n\nx[^n][^m]\n", ...Opts::import(['from' => 'djot']));
        $losses = self::losses($result->diagnostics);
        self::assertSame([['import-attribute-dropped', 10, 14]], $losses);
        $dropped = static fn (Diagnostic $d): bool => $d->code->value === 'import-attribute-dropped';
        $entry = array_values(array_filter($result->diagnostics, $dropped))[0];
        self::assertSame('render-loss', $entry->channel->value);
        self::assertSame('footnote', $entry->foreignType);
        self::assertSame('Carve cannot represent attributes on a footnote definition; they were dropped.', $entry->message);
    }

    /**
     * @return array<string, array{string, array<array{string, int, int}>}>
     */
    public static function cases(): array
    {
        $at = static fn (int $start, int $end): array => ['import-attribute-dropped', $start, $end];

        return [
            // carve-js#5906: 0.1.17 reports each attribute block (`line:1`, `line:2`).
            'one loss per block' => ["{#a}\n{.b}\n[^n]: note\n\nx[^n]\n", [$at(0, 4), $at(5, 9)]],
            'blocks after a paragraph' => ["x[^n]\n\n{.a}\n{.b}\n[^n]: y\n", [$at(7, 11), $at(12, 16)]],
            'UTF-8 offsets' => ["é\n\n{.c}\n[^n]: x\n\nx[^n] `c`\n", [$at(4, 8)]],
            'two notes' => ["{.a}\n[^a]: one\n\n{.b}\n[^b]: two\n\nx[^a][^b]\n", [$at(0, 4), $at(16, 20)]],
            'not a heading right above' => ["# h\n{.c}\n[^n]: note\n\nx[^n]\n", [$at(4, 8)]],
            'a multi-line block' => ["{.a\n .b}\n[^n]: note\n\nx[^n]\n", [$at(0, 3)]],
            'a comment block before an id' => ["x[^n]\n\n{%c%}\n{#i}\n[^n]: y\n", [$at(13, 17)]],
            'a comment block only' => ["{%c%}\n[^n]: y\n\nx[^n]\n", []],
            'an empty class group only' => ["{.}\n[^n]: y\n\nx[^n]\n", []],
            'an empty class group after a real loss' => ["{.a}\n[^a]: alpha\n\n{.}\n[^b]: beta\n", [$at(0, 4)]],
            'a class with a comment' => ["{.a %c%}\n[^n]: y\n\nx[^n]\n", [$at(0, 8)]],
            'two brace groups on a line' => ["x[^n]\n\n# h\n{%x%}{.y}\n{.a %c%}\n[^n]: y\n", [$at(21, 29)]],
            'an unclosed comment to the brace' => ["{.b}\n{.a %c}\n[^n]: y\n\nx[^n]\n", [$at(0, 4), $at(5, 12)]],
            'an open comment block' => ["{.a}\n{%c}\n[^n]: y\n\nx[^n]\n", [$at(0, 4)]],
            'no attributes' => ["[^n]: plain\n\nx[^n] `c`\n", []],
            'attributes of a paragraph' => ["{.c}\npara\n\n[^n]: plain\n\nx[^n]\n", []],
            'in a block quote' => ["a\n\n> {.c}\n> [^n]: note\n\nx[^n]\n", [$at(5, 9)]],
            'in a list item' => ["a\n\n- b\n\n  {.c}\n  [^n]: note\n\nx[^n]\n", [$at(10, 14)]],
            'the winning definition' => ["{.c}\n[^n]: one\n\n[^n]: two\n\nx[^n]\n", []],
        ];
    }

    /**
     * @param string $input
     * @param array<array{string, int, int}> $expected
     */
    #[DataProvider('cases')]
    public function testReportsOneLossPerAttributeBlockAtItsLine(string $input, array $expected): void
    {
        self::assertSame($expected, self::losses(Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, int, int}>
     */
    private static function losses(array $diagnostics): array
    {
        $out = [];
        foreach ($diagnostics as $d) {
            if ($d->code->value === 'import-attribute-dropped') {
                $out[] = [$d->code->value, $d->range?->startOffset, $d->range?->endOffset];
            }
        }

        return $out;
    }
}
