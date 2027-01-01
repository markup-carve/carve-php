<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117, C2-W-124: in a write with a loss every text that has a spelling keeps its escape, and each loss is
 * reported once, at the node or field that does not read back.
 */
final class GeneratedLosses7806Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testWritesTheTextAndReportsTheLoss(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        yield 'paragraph behind a lost extension and a line comment' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a'],
                        ['type' => 'comment', 'form' => 'line', 'value' => 'x'],
                        [
                            'type' => 'inline_extension',
                            'name' => 'kbd',
                            'children' => [['type' => 'comment', 'form' => 'line', 'value' => 'y']],
                        ],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a'],
                        ['type' => 'comment', 'form' => 'line', 'value' => 'c'],
                        ['type' => 'code', 'value' => 'c'],
                    ],
                ],
            ],
            "a %% x:kbd[ %% y]\n\na %% c`c`\n",
            [
                'field-unspellable /children/0/children/1/value',
                'structure-unspellable /children/0/children/2',
                'structure-unspellable /children/0/children/2/children/0',
                'field-unspellable /children/1/children/1/value',
                'structure-unspellable /children/1/children/2',
            ],
        ];
    }
}
