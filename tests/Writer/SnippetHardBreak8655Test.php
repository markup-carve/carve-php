<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-159: a hard break at the end of a snippet value is a backslash at the end of the line, without a loss.
 */
final class SnippetHardBreak8655Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'behind text' => ["a\\\n", "a\\\n"],
            'alone' => ["\\ \n", "\\\n"],
            'above a paragraph' => ["a\\\nb\n", "a\\\n\nb\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testFormatAndWriteKeepTheBreak(string $source, string $expected): void
    {
        $formatted = Carve::formatWithDiagnostics('{$v}: ' . $source);
        self::assertSame('{$v}: ' . $expected, $formatted->source);
        self::assertSame([], $formatted->diagnostics);

        $written = Carve::writeWithDiagnostics(Carve::parse('{$v}: ' . $source));
        self::assertSame('{$v}: ' . $expected, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    /**
     * @return array<string, array{list<array<string, string>>, string}>
     */
    public static function lostBreaks(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];

        return [
            'content behind it' => [[$text('a'), ['type' => 'hard_break'], $text('b')], "a b\n"],
            'soft break' => [[$text('a'), ['type' => 'soft_break']], "a\n"],
            'behind a line comment' => [
                [$text('a'), ['type' => 'comment', 'form' => 'line', 'value' => 'x'], ['type' => 'hard_break']],
                "a %% x\n",
            ],
        ];
    }

    /**
     * @param list<array<string, string>> $children
     * @param string $expected
     */
    #[DataProvider('lostBreaks')]
    public function testAnyOtherBreakIsALoss(array $children, string $expected): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'snippet_definition', 'name' => 'v', 'children' => $children]],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame('{$v}: ' . $expected, $written->source);
        self::assertSame(['structure-unspellable'], array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            $written->diagnostics,
        ));
    }
}
