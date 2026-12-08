<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-238: a bracket inside a code span does not end a leaf label. Ported from carve-js
 * test/leaf-label-code-span-7325.test.ts (carve#7325).
 */
final class LeafLabelCodeSpanTest extends TestCase
{
    /**
     * @return array<string, array{string, string, array<mixed>}>
     */
    public static function clauseCases(): array
    {
        return [
            'CC-2727' => [
                "::kbd[`]`]\n",
                '<div class="ext-kbd"><code>]</code></div>',
                [['type' => 'leaf_extension', 'name' => 'kbd', 'children' => [['type' => 'code', 'value' => ']']]]],
            ],
            'CC-2728' => [
                "::a[`x[`]\n",
                '<div class="ext-a"><code>x[</code></div>',
                [['type' => 'leaf_extension', 'name' => 'a', 'children' => [['type' => 'code', 'value' => 'x[']]]],
            ],
            'CC-2729' => [
                "::m[\$`a]`]\n",
                '<div class="ext-m"><span class="math inline" role="math">\\(a]\\)</span></div>',
                [['type' => 'leaf_extension', 'name' => 'm', 'children' => [['type' => 'math', 'display' => false, 'value' => 'a]']]]],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<mixed> $children
     */
    #[DataProvider('clauseCases')]
    public function testClauseCase(string $source, string $html, array $children): void
    {
        self::assertSame($html, Carve::render($source));
        self::assertEquals($children, self::blocks($source));
        $output = Carve::writeWithDiagnostics(Carve::parse($source));
        self::assertSame([], $output->diagnostics);
        self::assertSame($source, $output->source);
    }

    /**
     * @return array<array{string, string}>
     */
    public static function runShapes(): array
    {
        return [
            ["::a[`a``]b`]\n", 'leaf_extension'],
            ["::a[``a`]b``]\n", 'leaf_extension'],
            ["::a[\\`x]\n", 'leaf_extension'],
            ["::a[`x] tail\n", 'paragraph'],
        ];
    }

    #[DataProvider('runShapes')]
    public function testMixedRunLengthsAndEscapedOrUnclosedOpeners(string $source, string $type): void
    {
        self::assertSame($type, self::blocks($source)[0]['type']);
    }

    public function testUnmatchedRunsStayLineLocal(): void
    {
        $blocks = self::blocks(str_repeat("::a[`x]\n", 1000));
        self::assertCount(1000, $blocks);
        foreach ($blocks as $block) {
            self::assertSame('leaf_extension', $block['type']);
        }
    }

    /**
     * @return array<array{string}>
     */
    public static function otherHosts(): array
    {
        return [
            ["[^n]: ::a[`]`]\n"],
            [":: term\n: ::a[`]`]\n"],
            ["{.wide}\n::a[`]`]\n"],
        ];
    }

    #[DataProvider('otherHosts')]
    public function testOtherLeafHosts(string $source): void
    {
        self::assertStringContainsString('"type":"leaf_extension"', (string)json_encode(self::blocks($source)));
    }

    public function testThousandSiblingLabels(): void
    {
        for ($index = 0; $index < 1000; $index++) {
            [$source, $shouldOpen, $roundtrip] = self::variant($index);
            $blocks = self::blocks($source);
            self::assertSame($shouldOpen, str_contains((string)json_encode($blocks), '"type":"leaf_extension"'), $source);
            if ($roundtrip) {
                $output = Carve::writeWithDiagnostics(Carve::parse($source));
                self::assertSame([], $output->diagnostics, $source);
                self::assertEquals($blocks, self::blocks($output->source), $source);
            }
        }
    }

    /**
     * @param int $index
     *
     * @return array{string, bool, bool}
     */
    private static function variant(int $index): array
    {
        $contents = [']', '[', 'x]y', 'x[y', 'x\\]y', '[x]', 'a]b[c', 'x'];
        $hosts = [
            static fn (string $line): string => $line,
            static fn (string $line): string => '- ' . $line,
            static fn (string $line): string => '> ' . $line,
            static fn (string $line): string => "::: box\n" . $line . ":::\n",
        ];
        $ticks = str_repeat('`', 1 + $index % 4);
        $inner = $contents[intdiv($index, 4) % count($contents)];
        $nested = str_repeat('[', intdiv($index, 32) % 4);
        $closing = str_repeat(']', strlen($nested));
        $form = intdiv($index, 128) % 5;
        $span = $ticks . $inner . $ticks;
        $bodies = [
            $nested . $span . $closing,
            $nested . '$' . $span . $closing,
            $nested . 'x\\]' . $span . $closing,
            $nested . $ticks . 'x' . $closing,
            $nested . $span . $closing . '[',
        ];
        $source = $hosts[intdiv($index, 7) % count($hosts)]("::a[v{$index} {$bodies[$form]}]\n");

        return [$source, $form !== 4, $form < 3 && $index % 11 === 0];
    }

    /**
     * @param string $source
     *
     * @return array<array<string, mixed>>
     */
    private static function blocks(string $source): array
    {
        $tree = json_decode(Engine::toJson($source), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);
        self::assertIsArray($tree['children']);

        return self::withoutPositions($tree['children']);
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function withoutPositions(array $value): array
    {
        unset($value['pos']);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::withoutPositions($item);
            }
        }

        return $value;
    }
}
