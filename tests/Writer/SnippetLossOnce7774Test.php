<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-124: a snippet definition that reads back as a paragraph stands for its value (#7774).
 */
final class SnippetLossOnce7774Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sources(): iterable
    {
        yield 'a tab and one CR' => ['{$v}: ' . "\t\r", ['structure-unspellable /children/0']];
        yield 'one CR' => ['{$v}: ' . "\r", ['structure-unspellable /children/0']];
        yield 'blanks and one CR behind a paragraph' => ["p\n\n" . '{$v}: ' . "\t \r", ['structure-unspellable /children/1']];
        yield 'a definition that reads back' => ['{$v}: ' . "a\r", ['field-unspellable /children/0/children/0/value']];
    }

    /**
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('sources')]
    public function testTheDefinitionIsReportedOnce(string $source, array $losses): void
    {
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame($source . "\n", $written->source);
        self::assertSame($losses, self::losses($written->diagnostics));
    }

    public function testADefinitionWithABreakWrittenAsASpaceKeepsItsFieldLoss(): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"snippet_definition","name":"x","children":['
                . '{"type":"text","value":"x"},{"type":"soft_break"},{"type":"text","value":"abc\r"}]}]}',
        ));

        self::assertContains('field-unspellable /children/0/children/2/value', self::losses($written->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string>
     */
    private static function losses(array $diagnostics): array
    {
        return array_values(array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $diagnostics));
    }
}
