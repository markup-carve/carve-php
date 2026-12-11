<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/djot-note-attributes-7238.test.ts (carve-js#6043): the 0.1.17 note-metadata fixture
// reports the attribute block's own source line, even in containers.
final class DjotNoteAttributes7238Test extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function cases(): array
    {
        return [
            'list' => ["- {.c}\n  [^n]: note\n\nx[^n]", 1],
            'list-note-paragraphs' => ["- {.c}\n  [^n]: note\n\n  a\n\n  b\n\nx[^n]", 1],
            'list-note-sibling-paragraph' => ["- {.c}\n  [^n]: note\n\n  a\n- b\n\nx[^n]", 1],
            'tab-list' => ["-\t{.c}\n\t[^n]: note\n\n\tpara2\n\nx[^n]", 1],
            'list-sibling' => ["- {.c}\n  [^n]: note\n- b\n\nx[^n]", 1],
            'ordered-list' => ["1. {.c}\n   [^n]: note\n\nx[^n]", 1],
            'alpha-list' => ["a. {.c}\n   [^n]: note\n\nx[^n]", 1],
            'roman-list' => ["iv. {.c}\n    [^n]: note\n\nx[^n]", 1],
            'quote-in-list' => ["- > {.c}\n  > [^n]: note\n\nx[^n]", 1],
            'list-in-quote' => ["> - {.c}\n>   [^n]: note\n>\n> x[^n]", 1],
            'pending-list-outdent' => ["- {.c}\n[^n]: note\n\nx[^n]", 1],
            'next-list-item' => ["- a\n- {.c}\n  [^n]: note\n\nx[^n]", 2],
            'container-attributes' => ["{.a}\n- {.b}\n  [^n]: note\n\nx[^n]", 2],
            'quote-attributes' => ["{.a}\n> {.b}\n> [^n]: note\n>\n> x[^n]", 2],
            'separated' => ["{.c}\n\n[^n]: note\n\nx[^n]", 1],
        ];
    }

    #[DataProvider('cases')]
    public function testReportsOnlyTheDroppedFootnoteAttribute(string $input, int $line): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame([['import-attribute-dropped', $line]], self::lines($result->diagnostics));
    }

    public function testKeepsAQuoteAttributeAndReportsEachOfTwoDroppedNoteBlocksOnce(): void
    {
        $result = Carve::importDocument("{.a}\n> {.b}\n> {.c}\n> [^n]: note\n>\n> x[^n]", ...Opts::import(['from' => 'djot']));

        self::assertStringContainsString('{.a}', $result->source);
        self::assertSame([['import-attribute-dropped', 2], ['import-attribute-dropped', 3]], self::lines($result->diagnostics));
    }

    /**
     * The readiness cases of markup-carve/carve#7265.
     *
     * @return array<string, array{string, string, int, int}>
     */
    public static function readinessCases(): array
    {
        return [
            'CC-2674' => ["- {.c}\n  [^n]: note\n\nx[^n]\n", "- %%\n\n[^n]: note\n\nx[^n]\n", 1, 3],
            'CC-2675' => ["{.a}\n> {.b}\n> [^n]: note\n>\n> x[^n]\n", "{.a}\n> x[^n]\n\n[^n]: note\n", 2, 3],
        ];
    }

    #[DataProvider('readinessCases')]
    public function testReadinessCase(string $stdin, string $stdout, int $line, int $column): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $stdin);
        rewind($in);
        $status = Command::main(['import', '--from', 'djot', '-'], $in, $out, $err);
        rewind($out);
        rewind($err);
        $stderr = (string)stream_get_contents($err);

        self::assertSame(0, $status, $stderr);
        self::assertSame($stdout, (string)stream_get_contents($out));
        preg_match_all('/^(<stdin>):(\d+):(\d+): warning (\S+) /m', $stderr, $matches, PREG_SET_ORDER);
        self::assertSame([['<stdin>', (string)$line, (string)$column, 'import-attribute-dropped']], array_map(
            static fn (array $m): array => array_slice($m, 1),
            $matches,
        ));
        self::assertSame(1, substr_count($stderr, "\n"));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, int|null}>
     */
    private static function lines(array $diagnostics): array
    {
        return array_map(static fn ($d): array => [$d->code->value, $d->sourceLine], $diagnostics);
    }
}
