<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-006: an empty text hides no space, and a block opener behind a dropped leading blank is escaped.
 */
final class EmptyTextAndLeadingBlank7707Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function cases(): array
    {
        return [
            'empty text behind a space' => [
                '{"type":"text","value":"x "},{"type":"text","value":""},'
                    . '{"type":"inline_extension","name":"wiki","children":[{"type":"text","value":"b"}]}',
                "x :wiki[b]\n",
                [],
            ],
            'empty texts around a space' => [
                '{"type":"text","value":"x"},{"type":"text","value":""},{"type":"text","value":" "},'
                    . '{"type":"text","value":""},'
                    . '{"type":"inline_extension","name":"wiki","children":[{"type":"text","value":"b"}]}',
                "x :wiki[b]\n",
                [],
            ],
            'colon run behind a dropped space' => [
                '{"type":"text","value":" ::: x"}',
                " \\::: x\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'heading behind a dropped space' => [
                '{"type":"text","value":" = x"}',
                " \\= x\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'bullet behind a dropped space' => [
                '{"type":"text","value":" - x"}',
                " \\- x\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'quote behind a dropped space' => [
                '{"type":"text","value":" > x"}',
                " \\> x\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'table row behind a dropped space' => [
                '{"type":"text","value":" | x |"}',
                " \\| x |\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'ordered item behind a dropped space' => [
                '{"type":"text","value":" 1. x"}',
                " 1\\. x\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'fence behind a dropped space' => [
                '{"type":"text","value":" ```"}',
                " \\```\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'thematic break behind a dropped space' => [
                '{"type":"text","value":" ***"}',
                " \\***\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
        ];
    }

    /**
     * @param string $children The JSON of the inline content of the paragraph.
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('cases')]
    public function testWrites(string $children, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[' . $children . ']}]}',
        ));

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }
}
