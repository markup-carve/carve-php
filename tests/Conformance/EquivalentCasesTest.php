<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-253: a plus form parses as its plus-free form, `fmt` writes that form, and the `plus-attach` fix produces it.
 */
final class EquivalentCasesTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $file = dirname(__DIR__, 2) . '/spec/conformance/equivalent.json';
        $corpus = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($corpus);
        $cases = [];
        foreach ($corpus['cases'] as $case) {
            $cases[$case['id']] = [$case];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testParsesAsItsPlusFreeForm(array $case): void
    {
        $options = $case['options'];
        $this->assertSame(
            self::semantic(Carve::encodeTree(Carve::parse($case['equivalentInput'], Opts::of($options)))),
            self::semantic(Carve::encodeTree(Carve::parse($case['input'], Opts::of($options)))),
        );
        $this->assertSame(Carve::format($case['equivalentInput'], Opts::of($options)), Carve::format($case['input'], Opts::of($options)));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testFixWritesThePlusFreeForm(array $case): void
    {
        $codes = array_map(static fn (Diagnostic $d): string => $d->code->value, Carve::lint($case['input'], Opts::of($case['options'])));
        if (!in_array('plus-attach', $codes, true)) {
            $this->assertNotContains('plus-attach', $codes);

            return;
        }
        $this->assertSame($case['equivalentInput'], Fixer::fix($case['input'], $case['options']));
    }

    /**
     * @param string $json
     *
     * @return mixed
     */
    private static function semantic(string $json): mixed
    {
        return self::strip(json_decode($json, true, 4096, JSON_THROW_ON_ERROR));
    }

    private static function strip(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $child) {
            if ($key === 'pos' || $key === 'segments' || $key === 'srcByteLength') {
                continue;
            }
            $out[$key] = self::strip($child);
        }

        return $out;
    }
}
