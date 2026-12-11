<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-117: a later line of a code span is refused only where it would open a block (carve-php#6232).
 */
final class MultilineCodeSpanFenceLineTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function canonicalForms(): array
    {
        return [
            // 0.1.18 tests/TestCase/Renderer/MultilineInlineCodeTest.php::testMultilineCodeKeepsItsPayloadAcrossRenderPaths, case 1578.
            'a backtick run with backticks behind it in a footnote' => [
                "r[^n]\n\n[^n]: p `x````\n    ```mid``` end` q\n",
                "r[^n]\n\n[^n]: p `x````\n  ```mid``` end` q\n",
            ],
            // 0.1.18 tests/TestCase/AnUnspellableVerbatimLineIsRefusedInEveryHostTest.php::spellableValues.
            'three backticks and a closing tick in an item' => ["- `a\n  ``` `\n", "- `a\n  ``` `\n"],
            'a colon run and a closing tick in a description' => [":: t\n: `a\n  :::`\n", ":: t\n: `a\n  :::`\n"],
            'a description mark in a description span' => [":: t\n: `a\n  : x` z\n", ":: t\n: `a\n  : x` z\n"],
            'a term mark in a description span' => [":: t\n: `a\n  :: x`\n", ":: t\n: `a\n  :: x`\n"],
        ];
    }

    #[DataProvider('canonicalForms')]
    public function testCanonicalForm(string $source, string $expected): void
    {
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame($expected, $result->source);
        self::assertSame([], array_map(fn ($d): string => $d->code->value, $result->diagnostics));
        self::assertTrue(TreeEquality::equal(self::tree($source), self::tree($result->source)), $result->source);
    }

    public function testAFenceOpenerStillRefusesTheSpan(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("- `a b`\n")), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('code', $tree['children'][0]['children'][0]['children'][0]['children'][0]['type'] ?? null);
        $tree['children'][0]['children'][0]['children'][0]['children'][0]['value'] = "a\n```\nb";

        $codes = array_map(fn ($d): string => $d->code->value, Carve::writeWithDiagnostics(Opts::document($tree))->diagnostics);

        self::assertContains('field-unspellable', $codes);
    }

    public function testSpanLinesAcrossHostsReadBack(): void
    {
        $hosts = [
            fn (string $s): string => $s,
            fn (string $s): string => '- ' . str_replace("\n", "\n  ", $s),
            fn (string $s): string => '> ' . str_replace("\n", "\n> ", $s),
            fn (string $s): string => "r[^n]\n\n[^n]: " . str_replace("\n", "\n    ", $s),
            fn (string $s): string => ":: t\n: " . str_replace("\n", "\n  ", $s),
        ];
        $lines = ['```x`', '``` `', '```mid``` end', '````a``', ':::`', '::x', ': x', ':: x', "::\tx", '::`'];
        $heads = ['a `', 'p `x````', '`', 'q ``'];
        $variants = 0;
        foreach ($hosts as $host) {
            foreach ($lines as $line) {
                foreach ($heads as $head) {
                    $tick = str_ends_with($head, '``') ? '``' : '`';
                    $source = $host($head . "\n" . $line . $tick) . "\n";
                    $result = Writer::formatWithDiagnostics($source);
                    self::assertTrue(TreeEquality::equal(self::tree($source), self::tree($result->source)), $source);
                    self::assertNotContains('field-unspellable', array_map(
                        fn ($d): string => $d->code->value,
                        $result->diagnostics,
                    ), $source);
                    $variants++;
                }
            }
        }
        self::assertSame(200, $variants);
    }

    /**
     * @return array<mixed>
     */
    private static function tree(string $source): array
    {
        return (new ReadonlyInput())->tree(Carve::parse($source, null, false));
    }
}
