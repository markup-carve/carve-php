<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Lint\AttributeBlockScanner;
use MarkupCarve\Carve\Test\Support\Linearity;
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
        self::assertSame(8192, self::scanQuotedBraces(8192));

        $excess = Linearity::excess(static fn () => self::scanQuotedBraces(1024), static fn () => self::scanQuotedBraces(8192), 8);
        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testAQuadraticScanFails(): void
    {
        $scan = static fn (int $count): int => self::scanQuotedBraces($count);

        self::assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($scan, 1024));
    }

    private static function scanQuotedBraces(int $count): int
    {
        return count((new AttributeBlockScanner(str_repeat('{"}"', $count)))->matchAll());
    }
}
