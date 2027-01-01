<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: each loss has one report, at the node that did not read back.
 */
final class ReportOncePerLossTest extends TestCase
{
    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function rawSpans(): array
    {
        $attrs = ',"attrs":{"classes":["c"]}';
        $lost = 'structure-unspellable /children/0/children/0';
        $field = 'field-unspellable /children/0/children/0/attrs';

        return [
            'format and attributes that have no spelling' => [self::raw('=1', $attrs), "`<b>`{==1}\n", [$lost]],
            'format that has no spelling' => [self::raw('=1', ''), "`<b>`{==1}\n", [$lost]],
            'empty format' => [self::raw('', $attrs), "`<b>`{=}\n", [$lost]],
            'attributes alone' => [self::raw('html', $attrs), "`<b>`{=html}\n", [$field]],
            'neither' => [self::raw('html', ''), "`<b>`{=html}\n", []],
        ];
    }

    /**
     * @param string $inline
     * @param string $source
     * @param list<string> $reports
     */
    #[DataProvider('rawSpans')]
    public function testRawSpanWithoutSpelling(string $inline, string $source, array $reports): void
    {
        self::assertWrites('{"type":"paragraph","children":[' . $inline . ']}', $source, $reports);
    }

    /**
     * @param string $block
     * @param string $source
     * @param list<string> $reports
     * @param string $extensions
     */
    private static function assertWrites(string $block, string $source, array $reports, string $extensions = ''): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[' . $extensions . '],"children":[' . $block . ']}',
        ));
        $entries = array_map(
            static fn (Diagnostic $entry): string => $entry->knownCode()?->value . ' ' . $entry->path,
            $written->diagnostics,
        );

        self::assertSame([$source, $reports], [$written->source, $entries]);
    }

    private static function raw(string $format, string $attrs): string
    {
        return '{"type":"raw_inline","format":"' . $format . '","value":"<b>"' . $attrs . '}';
    }
}
