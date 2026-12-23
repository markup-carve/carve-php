<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The four shapes of carve-php#7729. The same rows stand in the carve-js and carve-rs suites.
 */
final class RareShapes7729Test extends TestCase
{
    /**
     * @var string
     */
    private const FENCE = "``` php foo=\nx\n```\n";

    public function testAnImageFormsBehindAnUnclosedNote(): void
    {
        $source = '^[![[^] %% ](u)';
        $html = '<p>^[<img src="u" alt="[^] %% "></p>';

        self::assertSame($html, rtrim(Carve::render($source)));
        self::assertSame($html, rtrim(Carve::render(Carve::format($source))));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function canonicalSources(): iterable
    {
        yield 'empty label' => ["![%%^[[^[^]](u)\n", "![%%^[[^[^]](u)\n"];
        yield 'percent signs' => ["![^[[^[%%]](u)\n", "![^[[^[%%]](u)\n"];
        yield 'link text' => ["^[a [^[b]](/u) z\n", "^[a [^[b]](/u) z\n"];
        yield 'escaped caret' => ["^[a [\\^[b]](/u) z\n", "^[a [^[b]](/u) z\n"];
        yield 'escaped caret of a span' => ["^[a [\\^[b] c]{.x}\n", "^[a [^[b] c]{.x}\n"];
        yield 'caret with no note before it' => ["a [\\^[b]](/u) z\n", "a [\\^[b]](/u) z\n"];
        yield 'percent and carriage return' => ["> > {%\r%}\r", "> > {% \r %}\r\n"];
        yield 'code between braces' => ["> >`=``}`}`\n", "> >`=``}`}`\n"];
    }

    #[DataProvider('canonicalSources')]
    public function testFormatWritesTheSourceTheOtherEnginesWrite(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::formatWithDiagnostics($source)->source);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function findings(): iterable
    {
        $ids = "{#x}\na\n\n{#x}\nb\n";

        yield 'an id before a fence' => ["$ids\n" . self::FENCE, ['duplicate-id@9', 'fence-title-syntax@24']];
        yield 'a fence before an id' => [self::FENCE . "\n$ids", ['fence-title-syntax@8', 'duplicate-id@29']];
        yield 'both on one node' => [
            "{#x}\na\n\n{#x}\n" . self::FENCE,
            ['duplicate-id@9', 'fence-title-syntax@21'],
        ];

        yield 'an open container around its title' => [
            "a [b]{#x} [c]{#x #y}\n\n::: note Title\n\nbody\n",
            ['unclosed-container-fence@22', 'fence-title-syntax@31'],
        ];

        yield 'definitions between fences' => [
            self::FENCE . "\n[r]: /u\n\n[r]: /v\n\n[x][r]\n\n" . self::FENCE,
            ['fence-title-syntax@8', 'duplicate-link-reference-definition@29', 'fence-title-syntax@54'],
        ];

        // The losses of the writer follow the findings, also where they stand earlier.
        yield 'a loss before a finding' => [
            "a\rb \r\r\n\n" . self::FENCE . "\n$ids",
            ['fence-title-syntax@16', 'duplicate-id@37', 'field-unspellable@0'],
        ];
    }

    /**
     * C2-W-164.
     *
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('findings')]
    public function testFormatListsParseFindingsInSourceOrder(string $source, array $expected): void
    {
        self::assertSame($expected, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . '@' . $entry->range?->startOffset,
            Carve::formatWithDiagnostics($source)->diagnostics,
        ));
    }
}
