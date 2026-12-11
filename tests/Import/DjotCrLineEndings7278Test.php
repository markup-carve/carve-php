<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/djot-cr-line-endings-7278.test.ts (carve-js#6057): a lone CR breaks a Djot line
// as LF and CRLF do, so CR-only input imports like its LF twin.
final class DjotCrLineEndings7278Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function cases(): array
    {
        return [
            'separated' => ["{.a}\n\n[^n]: note\n\nx[^n]"],
            'attached' => ["{.c}\n[^n]: note\n\nx[^n]"],
            'list' => ["- {.c}\n  [^n]: note\n\n  a\n\n  b\n\nx[^n]"],
            'list-sibling' => ["- {.c}\n  [^n]: note\n- b\n\nx[^n]"],
            'quote' => ["{.a}\n> {.b}\n> {.c}\n> [^n]: note\n>\n> x[^n]"],
            'two-separated' => ["{.a}\n\n{.b}\n\n[^n]: note\n\nx[^n]"],
        ];
    }

    #[DataProvider('cases')]
    public function testImportsCrOnlyInputLikeLfInput(string $input): void
    {
        self::assertSame(self::imported($input), self::imported(str_replace("\n", "\r", $input)));
    }

    public function testReportsTheBlankSeparatedFootnoteAttributeWithCrOnlyLineEndings(): void
    {
        $result = Carve::importDocument("{.a}\r\r[^n]: note\r\rx[^n]", ...Opts::import(['from' => 'djot']));

        self::assertSame("[^n]: note\n\nx[^n]\n", $result->source);
        self::assertSame([['import-attribute-dropped', 1, 0, 4]], array_map(
            static fn ($d): array => [$d->code->value, $d->sourceLine, $d->range?->startOffset, $d->range?->endOffset],
            $result->diagnostics,
        ));
    }

    // CC-2706 (markup-carve/carve#7286).

    public function testReadinessCase(): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, "{.a}\r\r[^n]: note\r\rx[^n]\r");
        rewind($in);
        $status = Command::main(['import', '--from', 'djot', '-'], $in, $out, $err);
        rewind($out);
        rewind($err);
        $stderr = (string)stream_get_contents($err);

        self::assertSame(0, $status, $stderr);
        self::assertSame("[^n]: note\n\nx[^n]\n", (string)stream_get_contents($out));
        preg_match_all('/^<stdin>:(\d+):(\d+): warning (\S+) /m', $stderr, $matches, PREG_SET_ORDER);
        self::assertSame([['1', '1', 'import-attribute-dropped']], array_map(
            static fn (array $m): array => array_slice($m, 1),
            $matches,
        ));
    }

    /**
     * @return array{string, array<array{string, int|null, int|null, int|null}>}
     */
    private static function imported(string $input): array
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        return [
            $result->source, array_map(
                static fn ($d): array => [$d->code->value, $d->sourceLine, $d->range?->startOffset, $d->range?->endOffset],
                $result->diagnostics,
            ),
        ];
    }
}
