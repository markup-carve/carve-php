<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-124, C2-W-011 (carve-php#6683): a blank line in a code span ends its paragraph, so the code node is what does
 * not read back. One structure loss at the node, as carve-js reports it.
 */
final class CodeSpanBlankLineTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function values(): array
    {
        return [
            'empty line' => ["a\n\nb", "x `a\n\nb`\n"],
            'line of a space' => ["a\n \nb", "x `a\n \nb`\n"],
            'line of a tab' => ["a\n\t\nb", "x `a\n\t\nb`\n"],
            'two empty lines' => ["a\n\n\nb", "x `a\n\n\nb`\n"],
            'value starting with a line feed' => ["\n\nb", "x `\n\nb`\n"],
            'space before the blank line' => ["a \n\nb", "x `a \n\nb`\n"],
        ];
    }

    #[DataProvider('values')]
    public function testOneLossAtTheCodeNode(string $value, string $source): void
    {
        $paragraph = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x '], ['type' => 'code', 'value' => $value]]];
        $result = Writer::writeBlocksWithDiagnostics([$paragraph]);

        $this->assertSame($source, $result->source);
        $this->assertSame(
            ['structure-unspellable /children/0/children/1'],
            array_map(static fn ($d): string => $d->code->value . ' ' . $d->path, $result->diagnostics),
        );
    }

    public function testHtmlImportReportsTheCodeNode(): void
    {
        $result = Carve::importDocument("<p><code>a\n\nb</code></p>");

        $this->assertSame("`a\n\nb`\n", $result->source);
        $this->assertSame(
            ['structure-unspellable /children/0/children/0'],
            array_map(static fn ($d): string => $d->code->value . ' ' . $d->path, $result->diagnostics),
        );
    }
}
