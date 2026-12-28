<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-138: the range of a dropped attribute holds its key and value (markup-carve/carve-js 6826).
 */
final class DroppedAttributeRange6826Test extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function sources(): array
    {
        return [
            'name in the content' => [':spoiler[data-marker]{data-marker=x}', ['22 data-marker=x']],
            'quoted value' => [':spoiler[a]{data-marker="x"}', ['12 data-marker="x"']],
            'escape in the value' => ['[a]{data-marker="a\\"b"}', ['4 data-marker="a\\"b"']],
            'two names' => [':spoiler[a]{data-marker=x data-carve-raw=y}', ['12 data-marker=x', '26 data-carve-raw=y']],
            'the last value' => ['[a](u){data-marker=y data-marker=x}', ['21 data-marker=x']],
            'equal attribute of a child' => ['[[a]{data-marker=x}]{data-marker=x}', ['5 data-marker=x', '21 data-marker=x']],
            'equal text in code' => ['`{data-marker=x}`{data-marker=x}', ['18 data-marker=x']],
            'attribute lines of a fence' => ["{.k data-marker=x}\n{#i}\n``` js\n{data-marker=x}\n```\n", ['4 data-marker=x']],
            'opener of a fence' => ["``` js {data-marker=x}\n{data-marker=x}\n```\n", ['8 data-marker=x']],
            'equal text in a title' => [
                "::: spoiler \"t{data-marker=x}\" {data-marker=x}\na\n:::\n", ['32 data-marker=x'],
            ],
            'claimed fence' => ["{data-marker=x}\n``` mermaid\na\n```\n^ c {data-marker=x}\n", ['1 data-marker=x']],
            'opener of a claimed fence' => ["{.k}\n``` mermaid {data-marker=x}\n{data-marker=x}\n```\n", ['18 data-marker=x']],
            'list item' => ["-{data-marker=x} a\n", ['2 data-marker=x']],
            'table cell' => ["| a |{data-marker=x} b |\n", ['6 data-marker=x']],
            'literal text at the end of an open fence' => ["{data-marker=x}\n``` js\n{data-marker=x}", ['1 data-marker=x']],
            'brace in a destination' => ['[a]({a=b){data-marker=x}', ['10 data-marker=x']],
            'cell with an alignment' => ["|{> data-marker=x} a |\n", ['4 data-marker=x']],
            'upper case' => ['[a]{Data-Marker=x}', ['4 Data-Marker=x']],
            'footnote definition' => ["{data-marker=x}\n[^a]: note\n\n[^a]\n", ['1 data-marker=x']],
            'footnote definition without a reference' => ["{data-marker=x}\n[^a]: note\n", ['1 data-marker=x']],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('sources')]
    public function testTheRangeHoldsTheAttribute(string $source, array $expected): void
    {
        $claims = ['carve.spoiler', FencedRender::mermaid()];
        foreach ([$claims, [...$claims, 'carve.index', 'carve.glossary']] as $extensions) {
            $ranges = [];
            foreach (Carve::renderWithDiagnostics($source, Opts::of(['extensions' => $extensions]))->diagnostics as $diagnostic) {
                $data = $diagnostic->jsonSerialize();
                if ($data['code'] === 'carrier-attribute-dropped' && isset($data['range'])) {
                    $start = $data['range']['startOffset'];
                    $ranges[] = $start . ' ' . substr($source, $start, $data['range']['endOffset'] - $start);
                }
            }
            sort($ranges, SORT_NATURAL);
            self::assertSame($expected, $ranges);
        }
    }
}
