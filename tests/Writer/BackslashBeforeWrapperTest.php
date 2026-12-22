<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-175, C2-W-097: a backslash before a wrapper without a spelling reads the first character of its content
 * (carve 8412).
 */
final class BackslashBeforeWrapperTest extends TestCase
{
    /**
     * @return array<string, array{list<array<string, mixed>>, string, list<string>}>
     */
    public static function provideInlines(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $caps = static fn (array ...$children): array => ['type' => 'small_caps', 'children' => $children];
        $root = '/children/0/children/';

        return [
            'nested wrappers' => [
                [$caps($text('a\\'), $caps($text('a\\'), $caps($text('a\\'), $caps($text('b')))))],
                'a\\a\\a\\b',
                [
                    $root . '0',
                    $root . '0/children/1',
                    $root . '0/children/1/children/1',
                    $root . '0/children/1/children/1/children/1',
                ],
            ],
            'letter' => [[$text('a\\'), $caps($text('b'))], 'a\\b', [$root . '1']],
            'letter two levels down' => [[$text('a\\'), $caps($caps($text('b')))], 'a\\b', [$root . '1', $root . '1/children/0']],
            'punctuation' => [[$text('a\\'), $caps($text('*b'))], 'a\\\\*b', [$root . '1']],
            'CR at the line end' => [
                [$text('a\\'), $caps($text("\r"))],
                "a\\\\\r",
                [$root . '1', $root . '1/children/0/value'],
            ],
            'markup' => [
                [$text('a\\'), $caps(['type' => 'strong', 'children' => [$text('b')]])],
                'a\\\\*b*',
                [$root . '1'],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $inlines
     * @param string $expected
     * @param list<string> $paths
     */
    #[DataProvider('provideInlines')]
    public function testWrite(array $inlines, string $expected, array $paths): void
    {
        $tree = Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $inlines]],
        ]));
        $result = Carve::writeWithDiagnostics($tree);

        $this->assertSame($expected . "\n", $result->source);
        $this->assertSame($paths, array_map(static fn ($entry): string => $entry->path, $result->diagnostics));
    }
}
