<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a paragraph at the bracket limit (C2-I-118) reports a lone CR it cannot spell, as one below the limit does.
 */
final class CappedParagraphCrLossTest extends TestCase
{
    /**
     * @return array<string, array{string, string|null}>
     */
    public static function paragraphs(): array
    {
        $nested = static fn (string $core, int $depth): string => str_repeat('[', $depth) . $core . str_repeat(']', $depth);

        return [
            'below the limit' => [$nested('x', 199) . "\r", '/children/0/children/0/value'],
            'at the limit' => [$nested('x', 200) . "\r", '/children/0/children/0/value'],
            'with an extension opener, carve#8783' => [$nested(':n[[]', 199) . "]\r", '/children/0/children/2/value'],
            'before a line ending' => [$nested('x', 200) . "\r\r\ny\n", '/children/0/children/0/value'],
            'in a strong' => ['*' . $nested(':n[[]', 199) . "*\r", '/children/0/children/1/value'],
            'inside a line' => [$nested('x', 200) . "\ry\n", null],
            'a CRLF ending' => [$nested('x', 200) . "\r\n", null],
        ];
    }

    #[DataProvider('paragraphs')]
    public function testReportsTheLostCr(string $source, ?string $path): void
    {
        $result = Carve::formatWithDiagnostics($source);
        $entries = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics);

        self::assertSame($path === null ? [] : ['field-unspellable ' . $path], $entries);
        if ($path === null) {
            self::assertSame($result->source, Carve::format($result->source));
        }
    }
}
