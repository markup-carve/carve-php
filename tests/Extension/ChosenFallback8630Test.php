<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-035: a fallback that a standard renderer chooses keeps the attributes, the language and the direction of its node
 * and is the output the node has without a renderer (markup-carve/carve#8630).
 */
final class ChosenFallback8630Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function inlines(): array
    {
        return [
            // CC-8798 and CC-8799 of the shared cases.
            'wiki' => [':wiki[|x]{.k} :wiki[|x]{:fr} :wiki[|x]', '<p><span class="k">x</span> <span lang="fr">x</span> x</p>'],
            'cite' => [
                ':cite[a]{.k} :cite[a]{:fr} :cite[a]{locator="p. 4"} :cite[a]',
                '<p><span class="k">a</span> <span lang="fr">a</span> <span locator="p. 4">a</span> a</p>',
            ],
            'an attribute that is never written' => [
                ':wiki[|x]{onclick=y} :cite[a]{onclick=y} :color[nope]{onclick=y}',
                '<p><span>x</span> <span>a</span> <span>nope</span></p>',
            ],
        ];
    }

    #[DataProvider('inlines')]
    public function testAnInlineFallbackKeepsTheAttributes(string $source, string $html): void
    {
        $result = Carve::renderWithDiagnostics($source, self::options(true));

        self::assertSame($html, $result->html);
        self::assertSame([], $result->diagnostics);
        self::assertSame($html, Carve::render($source, self::options(false)));
    }

    /**
     * CC-8800 of the shared cases, also inside a quote.
     */
    public function testAListTableFallbackKeepsTheAttributes(): void
    {
        $fields = ',"attrs":{"classes":["k"]},"lang":"fr","dir":"rtl"';
        $div = "<div class=\"k\" lang=\"fr\" dir=\"rtl\">\n  <p>a</p>\n  <p>b</p>\n</div>";
        $nested = "<div class=\"k\" lang=\"fr\" dir=\"rtl\">\n    <p>a</p>\n    <p>b</p>\n  </div>";
        foreach ([true, false] as $renderers) {
            self::assertSame($div, self::listTable($fields, false, $renderers));
            self::assertSame("<p>a</p>\n<p>b</p>", self::listTable('', false, $renderers));
            self::assertSame("<blockquote>\n  {$nested}\n</blockquote>", self::listTable($fields, true, $renderers));
            self::assertSame("<blockquote>\n  <p>a</p>\n  <p>b</p>\n</blockquote>", self::listTable('', true, $renderers));
        }
    }

    public function testAReservedKeyOfAListTableIsReportedOnce(): void
    {
        $tree = Carve::decodeTree(self::tree(',"attrs":{"classes":["k"],"keyValues":[["data-marker","x"]]}', false));
        foreach ([true, false] as $renderers) {
            $codes = array_map(
                static fn (Diagnostic $entry): string => $entry->code->value,
                Carve::renderWithDiagnostics($tree, self::options($renderers))->diagnostics,
            );

            self::assertSame(1, array_count_values($codes)['carrier-attribute-dropped'] ?? 0);
        }
    }

    public function testAResolvedCitationKeepsItsLanguage(): void
    {
        $source = ":cite[a]{:fr}\n\n::: references\n:: a\n: b\n:::\n";

        self::assertStringStartsWith('<p><span class="citation" lang="fr">[<a ', Carve::render($source, self::options(true)));
    }

    public function testAPlacedContentsListKeepsItsLanguageAndDirection(): void
    {
        $options = Opts::of(['extensions' => ['carve.tocPlacement'], 'renderers' => ['carve.tocPlacement' => 'standard']]);
        $json = str_replace('"lang":"fr"', '"lang":"fr","dir":"rtl"', Carve::encodeTree(Carve::parse("{:fr}\n::: toc\n:::\n\n= H\n")));

        self::assertStringStartsWith('<nav class="toc" lang="fr" dir="rtl" ', Carve::render(Carve::decodeTree($json), $options));
    }

    public function testCalloutsKeepTheirDirection(): void
    {
        $names = ['carve.codeCallouts'];
        $options = Opts::of(['extensions' => $names, 'renderers' => ['carve.codeCallouts' => 'standard']]);
        $json = Carve::encodeTree(Carve::parse("{:fr}\n```\na <1>\n```\n{:fr}\n<1> b\n"));
        $html = Carve::render(Carve::decodeTree(str_replace('"lang":"fr"', '"lang":"fr","dir":"rtl"', $json)), $options);

        self::assertStringContainsString('<pre lang="fr" dir="rtl">', $html);
        self::assertStringContainsString('<ol class="callouts" lang="fr" dir="rtl">', $html);
    }

    private static function listTable(string $fields, bool $quoted, bool $renderers): string
    {
        return Carve::render(Carve::decodeTree(self::tree($fields, $quoted)), self::options($renderers));
    }

    private static function tree(string $fields, bool $quoted): string
    {
        $paragraph = static fn (string $text): string => '{"type":"paragraph","children":[{"type":"text","value":"' . $text . '"}]}';
        $node = '{"type":"block_extension","name":"carve.listTable","version":"1","children":[],"slots":{"rows":['
            . $paragraph('r') . ']},"fallback":[' . $paragraph('a') . ',' . $paragraph('b') . ']' . $fields . '}';

        return '{"type":"document","astVersion":"3.0","extensions":[{"name":"carve.listTable","version":"1","required":false,'
            . '"slots":["rows"]}],"children":[' . ($quoted ? '{"type":"block_quote","children":[' . $node . ']}' : $node) . ']}';
    }

    private static function options(bool $renderers): Options
    {
        $names = ['carve.wiki', 'carve.cite', 'carve.colorSwatch', 'carve.listTable'];

        return Opts::of(['extensions' => $names, 'renderers' => $renderers ? array_fill_keys($names, 'standard') : []])
            ?? new Options();
    }
}
