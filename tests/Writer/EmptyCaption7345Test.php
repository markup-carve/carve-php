<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\TestCase;

final class EmptyCaption7345Test extends TestCase
{
    public function testReadinessCases(): void
    {
        $imported = Carve::importDocument(
            '<figure><img src="i.png" alt=""><figcaption><a></a></figcaption></figure>',
            ...Opts::import(['from' => 'html']),
        );
        self::assertSame("![](i.png)\n", $imported->source);
        self::assertSame(
            ['structure-unspellable /children/0/caption'],
            self::losses($imported->diagnostics),
        );

        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'code_block',
                    'value' => "x\n",
                    'caption' => ['type' => 'caption', 'children' => []],
                ],
            ],
        ];
        $written = Carve::writeWithDiagnostics(Opts::doc($tree));
        self::assertSame("```\nx\n```\n", $written->source);
        self::assertSame(['structure-unspellable /children/0/caption'], self::losses($written->diagnostics));
    }

    public function testOneThousandCaptionHostVariants(): void
    {
        for ($variant = 0; $variant < 1000; $variant++) {
            $host = intdiv($variant, 200);
            $number = intdiv($variant % 200, 20);
            $container = intdiv($variant % 20, 4);
            $sibling = $variant % 4;
            $source = self::variantSource($host, $number, $container, $sibling);
            $tree = (new ReadonlyInput())->tree(Carve::parse($source, null, false));
            $baseline = Carve::writeWithDiagnostics(Opts::doc($tree));
            self::assertSame([], self::losses($baseline->diagnostics), $source);
            $type = ['paragraph', 'code_block', 'table', 'block_quote', 'figure_group'][$host];
            $path = self::hostPath($tree, $type);
            self::assertNotNull($path, $source);
            $written = Carve::writeWithDiagnostics(Opts::doc(self::withEmptyCaption($tree, $path)));
            self::assertSame($baseline->source, $written->source, $source);
            self::assertSame(
                ['structure-unspellable ' . self::pathString($path) . '/caption'],
                self::losses($written->diagnostics),
                $source,
            );
        }
    }

    public function testEmptyCaptionDoesNotChangeClosedListEnding(): void
    {
        $source = "- a\n\n  ```\n  x\n  ```\n---son\n";
        $tree = (new ReadonlyInput())->tree(Carve::parse($source, null, false));
        $path = ['children', 0, 'children', 0, 'children', 1];
        $written = Carve::writeWithDiagnostics(Opts::doc(self::withEmptyCaption($tree, $path)));

        self::assertSame($source, $written->source);
        self::assertSame(
            ['structure-unspellable /children/0/children/0/children/1/caption'],
            self::losses($written->diagnostics),
        );
    }

    /**
     * @param array<mixed> $node
     * @param string $type
     * @param array<int|string> $path
     *
     * @return array<int|string>|null
     */
    private static function hostPath(array $node, string $type, array $path = []): ?array
    {
        $children = $node['children'] ?? null;
        foreach (is_array($children) ? $children : [] as $at => $child) {
            if (!is_array($child)) {
                continue;
            }
            $found = self::hostPath($child, $type, [...$path, 'children', $at]);
            if ($found !== null) {
                return $found;
            }
        }
        if (($node['type'] ?? null) === $type && ($type !== 'paragraph' || ($node['role'] ?? null) === 'image')) {
            return $path;
        }

        return null;
    }

    /**
     * @param array<mixed> $node
     * @param array<int|string> $path
     *
     * @return array<mixed>
     */
    private static function withEmptyCaption(array $node, array $path): array
    {
        if ($path === []) {
            $node['caption'] = ['type' => 'caption', 'children' => []];

            return $node;
        }
        $step = array_shift($path);
        $child = $node[$step] ?? null;
        self::assertIsArray($child);
        $node[$step] = self::withEmptyCaption($child, $path);

        return $node;
    }

    /**
     * @param array<int|string> $path
     */
    private static function pathString(array $path): string
    {
        return '/' . implode('/', $path);
    }

    private static function variantSource(int $host, int $number, int $container, int $sibling): string
    {
        $body = match ($host) {
            0 => "![alt](img$number.png)",
            1 => "```\ncode$number\n```",
            2 => "| cell$number |\n| row |",
            3 => "> quote$number",
            default => "::: figure\n![alt](img$number.png)\n:::"
        };
        $lines = explode("\n", $body);
        $body = match ($container) {
            1 => implode("\n", array_map(static fn (string $line): string => '> ' . $line, $lines)),
            2 => '- ' . array_shift($lines) . implode('', array_map(static fn (string $line): string => "\n  " . $line, $lines)),
            3 => "::: note\n" . $body . "\n:::",
            4 => '- > ' . array_shift($lines) . implode('', array_map(static fn (string $line): string => "\n  > " . $line, $lines)),
            default => $body,
        };

        return ($sibling & 1 ? "before\n\n" : '') . $body . ($sibling & 2 ? "\n\nafter" : '');
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function losses(array $diagnostics): array
    {
        return array_map(static fn ($diagnostic): string => $diagnostic->code->value . ' ' . $diagnostic->path, $diagnostics);
    }
}
