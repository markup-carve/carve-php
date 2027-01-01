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
     * C2-X-023: a written extension source is no loss, also in a table that is repaired for another cell.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function rows(): array
    {
        $wiki = '{"type":"inline_extension","name":"a.b","version":"1","children":[],'
            . '"fallback":[{"type":"text","value":"q"}],"source":{"form":"inline","name":"wiki","body":"m"}}';
        $blank = '{"type":"text","value":"a\\n\\nb"}';
        $cell = '/children/0/children/0/children/0/children/';

        return [
            'text that holds a blank line' => [
                self::cell($wiki) . ',' . self::cell($blank),
                "| :wiki[m] | a  b |\n",
                ["field-unspellable {$cell}1/children/0/children/0/value"],
            ],
            'source behind a letter' => [
                self::cell('{"type":"text","value":"A"},' . $wiki) . ',' . self::cell($blank),
                "{table header-rows=0}\n```csv\nAq,\"a\n\nb\"\n```\n",
                ["structure-unspellable {$cell}0/children/0/children/1"],
            ],
            'no other loss' => [self::cell($wiki) . ',' . self::cell('{"type":"text","value":"a"}'), "| :wiki[m] | a |\n", []],
        ];
    }

    /**
     * @param string $cells
     * @param string $source
     * @param list<string> $reports
     */
    #[DataProvider('rows')]
    public function testExtensionSourceInRow(string $cells, string $source, array $reports): void
    {
        self::assertWrites(
            '{"type":"table","columns":[{"type":"table_column"},{"type":"table_column"}],"children":[{"type":"table_body",'
                . '"children":[{"type":"table_row","children":[' . $cells . ']}]}]}',
            $source,
            $reports,
            '{"name":"a.b","version":"1","required":false,"slots":[]}',
        );
    }

    /**
     * C2-I-089: an inline note in another one is text, so the inner one is lost and the outer one stands.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function notes(): array
    {
        $ruby = '{"type":"ruby","pairs":[{"type":"ruby_pair","base":[{"type":"text","value":"c"}],'
            . '"annotation":[{"type":"text","value":"r"}]}]}';
        $blank = self::note(self::note('{"type":"text","value":" "}'));
        $lost = 'structure-unspellable /children/0/children/';

        return [
            'behind a lost node' => [$ruby . ',' . $blank, "c(r)^[^[ ]]\n", [$lost . '0', $lost . '1/children/0']],
            'in front of a lost node' => [$blank . ',' . $ruby, "^[^[ ]]c(r)\n", [$lost . '0/children/0', $lost . '1']],
            'with a letter' => [
                $ruby . ',' . self::note(self::note('{"type":"text","value":"a"}')),
                "c(r)^[^[a]]\n",
                [$lost . '0', $lost . '1/children/0'],
            ],
            'in an emphasis' => [
                $ruby . ',{"type":"emphasis","children":[' . $blank . ']}',
                "c(r)/^[^[ ]]/\n",
                [$lost . '0', $lost . '1/children/0/children/0'],
            ],
            'behind a text' => [
                $ruby . ',{"type":"text","value":" z "},' . $blank,
                "c(r) z ^[^[ ]]\n",
                [$lost . '0', $lost . '2/children/0'],
            ],
            'three notes' => [
                self::note(self::note(self::note('{"type":"text","value":"."}'))) . ',' . $ruby,
                "^[^[^[.]]]c(r)\n",
                [$lost . '0/children/0', $lost . '0/children/0/children/0', $lost . '1'],
            ],
        ];
    }

    /**
     * @param string $inlines
     * @param string $source
     * @param list<string> $reports
     */
    #[DataProvider('notes')]
    public function testNoteInNote(string $inlines, string $source, array $reports): void
    {
        self::assertWrites('{"type":"paragraph","children":[' . $inlines . ']}', $source, $reports);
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

    private static function cell(string $inlines): string
    {
        return '{"type":"table_cell","header":false,"children":[{"type":"cell_paragraph","children":[' . $inlines . ']}]}';
    }

    private static function note(string $inline): string
    {
        return '{"type":"inline_footnote","children":[' . $inline . ']}';
    }
}
