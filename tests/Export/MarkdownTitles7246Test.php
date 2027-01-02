<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Effective Markdown link titles from definitions and autolinks (carve#7246, port of carve-js#6042).
 */
final class MarkdownTitles7246Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function titles(): array
    {
        return [
            'definition link' => ["[a][r]\n\n[r]: /u {title=\"T\"}\n", "[a](/u \"T\")\n"],
            'definition image' => ["![a][r]\n\n[r]: /u {title=\"T\"}\n", "![a](/u \"T\")\n"],
            'autolink' => ["<https://x>{title=\"T\"}\n", "[https://x](https://x \"T\")\n"],
            'autolink empty title' => ["<https://x>{title=\"\"}\n", "[https://x](https://x \"\")\n"],
            'email autolink' => ["<a@b.c>{title=\"T\"}\n", "[a@b.c](mailto:a@b.c \"T\")\n"],
        ];
    }

    #[DataProvider('titles')]
    public function testWritesTheEffectiveTitle(string $source, string $expected): void
    {
        self::assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testTakesTheTitleOfTheDefinitionInTheIncludedFile(): void
    {
        $options = [
            'includes' => fn (array $request): array => [
                'id' => $request['path'],
                'text' => "[a][r]\n\n[r]: /child {title=\"child\"}\n",
            ],
        ];

        self::assertSame(
            "[r]: /root\n\n[a](/child \"child\")\n",
            Carve::writeTo('markdown', Carve::parse("[r]: /root {title=\"root\"}\n\n{{ a.crv }}\n", Opts::of($options))),
        );
    }
}
