<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasteAdapters6273Test extends TestCase
{
    /**
     * @return array<string, array{array{id: string, input: string, options: array{adapter: string, rawHtml?: bool},
     *     carve: string, treeJson: string, lossesJson: string}}>
     */
    public static function cases(): array
    {
        $cases = json_decode((string)file_get_contents(__DIR__ . '/paste-adapters-6273.json'), true, flags: JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($cases as $case) {
            $out[$case['id']] = [$case];
        }

        return $out;
    }

    /**
     * @param array{id: string, input: string, options: array{adapter: string, rawHtml?: bool},
     *     carve: string, treeJson: string, lossesJson: string} $case
     */
    #[DataProvider('cases')]
    public function testMergedSpecCase(array $case): void
    {
        $result = HtmlImporter::import($case['input'], $case['options']);
        self::assertSame($case['carve'], $result->source);
        self::assertJsonStringEqualsJsonString($case['treeJson'], Carve::encodeTree($result->tree));
        $losses = [];
        foreach ($result->jsonSerialize()['diagnostics'] as $entry) {
            if (!str_starts_with($entry['code'], 'import-')) {
                continue;
            }
            $losses[] = array_intersect_key($entry, array_flip(['code', 'range']));
        }
        self::assertJsonStringEqualsJsonString($case['lossesJson'], json_encode($losses, JSON_THROW_ON_ERROR));
    }

    public function testWordClipboardWithUnparsedListMetadataStillCleansDecoration(): void
    {
        $html = '<p class="MsoNormal keep" style="mso-list:unparsed;color:red">Text</p>';
        self::assertSame("{.keep style=\"color: red\"}\nText\n", HtmlImporter::import($html, ['adapter' => 'word'])->source);
    }

    public function testProducerVariants(): void
    {
        for ($at = 0; $at < 1000; $at++) {
            $level = 1 + $at % 3;
            $marker = ['1.', '·', 'A.', '(1)', 'AA.', 'V.'][$at % 6];
            $tag = $at % 10 === 0 ? 'h3' : 'p';
            $prefix = $at % 5 === 0 ? '<p>Before</p>' : '';
            $row = '<' . $tag . ' class=MsoListParagraph style="mso-list:l' . ($at % 7) . ' level' . $level
                . ' lfo1"><span style="mso-list:Ignore">' . $marker . '</span><b>Item ' . $at . '</b></' . $tag . '>';
            $source = HtmlImporter::import($prefix . $row, ['adapter' => 'word'])->source;
            self::assertStringContainsString('*Item ' . $at . '*', $source, 'Word variant ' . $at);
            self::assertStringNotContainsString('mso-list', $source, 'Word variant ' . $at);
            self::assertStringNotContainsString('·', $source, 'Word variant ' . $at);
            $container = ['p', 'div', 'blockquote'][$at % 3];
            $weight = ['600', '700', '900', 'bold'][$at % 4];
            $html = '<' . $container . '><b id="docs-internal-guid-' . $at . '" style="font-weight:normal">'
                . '<span style="font-weight:' . $weight . '">Bold' . $at . '</span> plain' . $at . ' '
                . '<span style="font-style:italic">Italic' . $at . '</span></b></' . $container . '>';
            $source = HtmlImporter::import($html, ['adapter' => 'google-docs'])->source;
            self::assertStringContainsString('*Bold' . $at . '*', $source, 'Docs variant ' . $at);
            self::assertStringContainsString('/Italic' . $at . '/', $source, 'Docs variant ' . $at);
            self::assertStringNotContainsString('*plain' . $at, $source, 'Docs variant ' . $at);
        }
    }

    public function testTextBehindAMarkerInOneComment(): void
    {
        $marker = '<!--[if !supportLists]><span style="mso-list:Ignore">1. </span><![endif]-->';
        foreach ([$marker, '<!--[if !supportLists]-->' . $marker . '1.<!--[endif]-->'] as $generated) {
            $html = '<p style="mso-list:l0 level1 lfo1">' . $generated . 'Review</p>';
            self::assertSame("- Review\n", HtmlImporter::import($html, ['adapter' => 'word'])->source);
        }
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function markers(): array
    {
        return [
            'Roman behind a letter' => [['A.', 'II)', 'III)'], "A.  T\n\nII) T\nIII) T\n"],
            'Roman one behind a letter' => [['A.', 'I)', 'II)'], "A.  T\n\nI) T\nII) T\n"],
            'Roman with the same delimiter' => [['A.', 'II.', 'III.'], "A.  T\nII.  T\nIII.  T\n"],
            'letters up to i' => [['h.', 'i.', 'j.'], "h. T\ni. T\nj. T\n"],
            'Roman with a gap' => [['III.', 'V.'], "III.  T\n\n\n\n{start=5}\nI.  T\n"],
        ];
    }

    /**
     * @param list<string> $markers
     * @param string $expected
     */
    #[DataProvider('markers')]
    public function testMarkersOfTwoLists(array $markers, string $expected): void
    {
        $html = '';
        foreach ($markers as $marker) {
            $html .= '<p style="mso-list:l0 level1 lfo1"><span style="mso-list:Ignore">' . $marker . ' </span>T</p>';
        }
        self::assertSame($expected, HtmlImporter::import($html, ['adapter' => 'word'])->source);
    }
}
