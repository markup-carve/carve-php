<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Lint\AttributeBlockScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The brace scanner answers what the spec's attribute-block pattern answers (carve#7696), in linear time.
 */
final class AttributeBlockScannerTest extends TestCase
{
    public function testTheScannedSourceIsTheSpecPattern(): void
    {
        $model = (string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/lint-model.json');
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        self::assertStringContainsString((string)json_encode(AttributeBlockScanner::SOURCE, $flags), $model);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function texts(): array
    {
        $texts = [
            '[x]{key="foo} [y]{#bad%}', 'a {k="x} [y]{#bad%}', '{"}"', "{'}'", '{"a}b"}', '{a\\}b}', '{\\', "{\"}\n}",
            "x\n{\"}", '{"}\\', '{"\\}}', '{"}"{"}"{"}', "{'\"}'\"}", "{\\\n}", '{}', '{{}}', "{\"}\n",
        ];
        // Every string of up to five characters over the alphabet that decides the pattern.
        $alphabet = ['{', '}', '"', "'", '\\', "\n", 'a'];
        $level = [''];
        for ($size = 1; $size <= 5; $size++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach ($alphabet as $char) {
                    $next[] = $prefix . $char;
                }
            }
            array_push($texts, ...array_filter($next, static fn (string $text): bool => str_contains($text, '{')));
            $level = $next;
        }
        $out = [];
        foreach ($texts as $text) {
            $out[json_encode($text, JSON_UNESCAPED_SLASHES) ?: $text] = [$text];
        }

        return $out;
    }

    #[DataProvider('texts')]
    public function testTheScannerMatchesThePattern(string $text): void
    {
        // `D`: the spec pattern's `$` is the end of the text, as in ECMAScript.
        preg_match_all('~' . AttributeBlockScanner::SOURCE . '~D', $text, $expected, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $spans = static fn (array $matches): array => array_map(static fn (array $m): array => $m['block'], $matches);

        self::assertSame($spans($expected), $spans((new AttributeBlockScanner($text))->matchAll()));
    }

    public function testAHostInsideAnUnmatchedQuotedCandidateGetsNoWarningOfItsOwn(): void
    {
        $found = array_map(
            static fn ($d): array => [$d->code->value, $d->range?->startOffset, $d->range?->endOffset],
            Carve::lint("[x]{key=\"foo} [y]{#bad%}\n"),
        );

        self::assertSame([['inline-attribute-as-text', 3, 24]], $found);
    }

    public function testALineOfQuotedBracesScansInLinearWork(): void
    {
        $line = str_repeat('{"}"', 8192);
        $start = hrtime(true);
        $count = count((new AttributeBlockScanner($line))->matchAll());
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertSame(8192, $count);
        self::assertLessThan(1.0, $elapsed);
    }
}
