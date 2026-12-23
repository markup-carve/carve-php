<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\WriterInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-A-175 (carve-js#6692): a `]` that a lost wrapper leaves in a label keeps its backslash where a backslash
 * before a letter stands in the label too.
 */
final class FlattenedLabelCloserTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function labels(): array
    {
        return [
            'CC-8381' => ['strong', 'd\\', 'z]', '*c[d\z\]]{}*'],
            'emphasis' => ['emphasis', 'd\\', 'z]', '/c[d\z\]]{}/'],
            'two closers' => ['strong', '\\', 'z]]', '*c[\z\]\]]{}*'],
            'backslash pair' => ['strong', 'd\\\\', 'z]', '*c[d\\\\\z\]]{}*'],
            'no backslash' => ['strong', 'd', 'z]', '*c[dz\]]{}*'],
        ];
    }

    #[DataProvider('labels')]
    public function testCloserStaysEscaped(string $wrapper, string $before, string $flattened, string $expected): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $label = [$text($before), ['type' => 'small_caps', 'children' => [$text($flattened)]]];
        $result = Carve::writeWithDiagnostics((new WriterInput())->document([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => $wrapper, 'children' => [$text('c'), ['type' => 'span', 'children' => $label]]]],
                ],
            ],
        ]));

        self::assertSame($expected . "\n", $result->source);
        self::assertSame(
            [['structure-unspellable', '/children/0/children/0/children/1/children/1']],
            array_map(static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path], $result->diagnostics),
        );
    }
}
