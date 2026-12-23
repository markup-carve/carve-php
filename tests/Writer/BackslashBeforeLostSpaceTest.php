<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-022, C2-W-097 (carve#8536): a no-break space at a line end is written as U+00A0, which needs no doubled backslash.
 */
final class BackslashBeforeLostSpaceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'CC-8588' => ['a\\\\\\ ' . "\r", "a\\\u{00A0}\n"],
            'two text backslashes' => ['a\\\\\\\\\\ ' . "\r", "a\\\\\\\u{00A0}\n"],
            'heading' => ['= a\\\\\\ ' . "\r", "= a\\\u{00A0}\n"],
            'behind a repaired bracket' => ['\\[x](u) a\\\\\\ ' . "\r", "\\[x](u) a\\\u{00A0}\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testFirstPassIsStable(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        self::assertSame($expected, $result->source);
        self::assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame($expected, Carve::format($expected));
    }

    public function testSuppliedTreeBeforeSoftBreak(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $children = [$text('[x](u) a\\'), ['type' => 'non_breaking_space'], ['type' => 'soft_break'], $text('b')];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];

        $result = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        self::assertSame("\\[x](u) a\\\u{00A0}\nb\n", $result->source);
        self::assertSame(
            ['/children/0/children/1'],
            array_map(static fn (Diagnostic $entry): string => $entry->path, $result->diagnostics),
        );
    }

    public function testSpelledSpaceKeepsBothBackslashes(): void
    {
        self::assertSame("*a\\\\\\ \r*\n", Carve::format("*a\\\\\\ \r*"));
        self::assertSame("a\\\\\\ b\n", Carve::format('a\\\\\\ b'));
    }

    public function testDelimiterBeforeLostSpaceStaysBare(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $children = [$text('a *'), ['type' => 'non_breaking_space'], ['type' => 'soft_break'], $text('x*')];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];

        $result = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        self::assertSame("a *\u{00A0}\nx*\n", $result->source);
    }
}
